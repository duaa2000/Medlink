<?php

namespace App\Services\Scheduling;

use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12 — Expected Time for an appointment as it is read.
 *
 * `ExpectedTimeCalculator` is pure arithmetic over a rank; this is the piece
 * that knows where the rank comes from. It loads a session's ordered internal
 * keys once and answers for every appointment in it.
 *
 * **Memoised per session, request-scoped.** A queue response renders one
 * appointment at a time, and each needs the same session-wide ordering to know
 * its rank — recomputing that per appointment would be a query per row on the
 * clinic's busiest screen. The cache lives for one request only, so it can
 * never serve a rank that a booking created meanwhile has changed.
 *
 * **Nothing is stored.** Expected Time is derived on read and has no column
 * (§20.2 F5). The never-earlier rule (§12.6) holds structurally, for the
 * reasons set out on ExpectedTimeCalculator.
 *
 * **v7 §12.2a (proposed):** the "later of slot and rank" lookup via
 * `ExpectedTimeCalculator::forKey()` is replaced by
 * `cascadingStartTimes()` — see that method's docblock for the recurrence
 * itself. This class's job is unchanged: load a session's state once per
 * request and answer for every appointment in it.
 */
class ExpectedTimeResolver
{
    /**
     * Ordered internal keys per session id.
     *
     * @var array<int, list<int>>
     */
    private array $orderedKeys = [];

    /**
     * Cascading start(r) per session id, indexed the same as `$orderedKeys` —
     * `$cascadingStarts[$sessionId][$i]` is the Expected Time for the visit
     * whose sort key is `$orderedKeys[$sessionId][$i]`.
     *
     * @var array<int, list<CarbonImmutable>>
     */
    private array $cascadingStarts = [];

    public function __construct(
        private readonly ExpectedTimeCalculator $calculator,
        private readonly SessionSchedule $schedule,
        private readonly SessionDelayService $delay = new SessionDelayService,
    ) {}

    /**
     * Null when the appointment cannot have one — see the two cases below.
     */
    public function forVisit(Visit $visit): ?CarbonImmutable
    {
        // §8.5: a staff insertion between two numbered appointments holds a key
        // and therefore a rank, so it *does* get a time. Only an appointment
        // with no key at all has no rank to compute one from.
        if ($visit->sort_key === null) {
            return null;
        }

        $session = $visit->sessionVisit;

        if ($session === null) {
            return null;
        }

        // A finished, cancelled or missed appointment has nothing expected of
        // it. Its rank is still counted for everyone else — that is what stops
        // a cancellation pulling the queue forward (§11, §13) — but publishing
        // a future time for it would be nonsense.
        if (in_array($visit->status, self::NO_TIME_EXPECTED, true)) {
            return null;
        }

        $maxPatients = (int) $session->max_patients;
        $sortKey = (int) $visit->sort_key;

        $rank = $this->calculator->rankOf($this->orderedKeysFor($session), $sortKey);

        if ($rank === null) {
            return null;
        }

        $starts = $this->cascadingStartsFor($session);
        $expectedTime = $starts[$rank - 1] ?? null;

        if ($expectedTime === null) {
            return null;
        }

        // An ordinary in-map slot deliberately keeps publishing its nominal
        // schedule time even while real "now" has moved past it — that is
        // what lets a not-yet-started session show its planned 09:00 rather
        // than something that looks like an examination is already underway.
        // Flooring that at "now" would be wrong, and would also hide genuine
        // Delta changes from the queue-shift diff (RealtimeNotifier), which
        // relies on this value moving only when the schedule itself actually
        // changes.
        //
        // Decision A (2026-09-21) superseded the former §21.10 note here: a
        // pre-Start appointment's own nominal time is **no longer** pinned to
        // the undelayed schedule while real pre-start delay accrues — see
        // `loadSessionState()`'s `$delaySeconds`/`$initialEffectiveFinish`.
        // The client no longer needs to separately combine this value with
        // the session's `delay_minutes`/`SessionDelayTicked` broadcast for
        // this pre-Start case; `expected_time` already reflects it.
        //
        // A key with **no slot at all** — appended past the end of the
        // placement map (§8.3.1) — has no such promise to keep: its published
        // time is pure queue rank, which says nothing about elapsed real
        // time. For a nearly empty session that rank is deliberately early
        // (§12's own rationale), but it must never be earlier than the
        // moment a patient could actually be seen. Flooring only this case
        // at "now" is safe under §12.6: "now" only ever advances, so
        // max(rank_time, now) can only stay the same or grow.
        if ($this->calculator->slotPositionOf($sortKey, $maxPatients) !== null) {
            return $expectedTime;
        }

        $now = CarbonImmutable::now($session->clinic?->timezone ?: config('app.timezone'));

        return $expectedTime->greaterThan($now) ? $expectedTime : $now;
    }

    /**
     * Statuses for which no Expected Time is published.
     *
     * @var list<string>
     */
    private const NO_TIME_EXPECTED = ['completed', 'cancelled', 'no_show'];

    /**
     * Every key in the session, ascending, **including cancelled and no-show
     * appointments** (§12 class note on ExpectedTimeCalculator). Their slots
     * stay occupied so nobody behind them moves earlier.
     *
     * @return list<int>
     */
    private function orderedKeysFor(SessionVisit $session): array
    {
        $this->loadSessionState($session);

        return $this->orderedKeys[(int) $session->id];
    }

    /**
     * v7 §12.2a (proposed) — the cascade, computed once per session and cached
     * for the rest of the request, same reasoning as `orderedKeysFor()`.
     *
     * @return list<CarbonImmutable>
     */
    private function cascadingStartsFor(SessionVisit $session): array
    {
        $this->loadSessionState($session);

        return $this->cascadingStarts[(int) $session->id];
    }

    /**
     * One query, feeding both `$orderedKeys` and `$cascadingStarts` — they must
     * agree on which visits exist and in what order, so they are built from the
     * same read rather than two separate ones that could observe different
     * states within one request.
     */
    private function loadSessionState(SessionVisit $session): void
    {
        $id = (int) $session->id;

        if (isset($this->orderedKeys[$id])) {
            return;
        }

        $maxPatients = (int) $session->max_patients;
        $timezone = $session->clinic?->timezone ?: config('app.timezone');

        $visits = $session->visits()
            ->whereNotNull('sort_key')
            ->orderBy('sort_key')
            ->get(['sort_key', 'status', 'started_at', 'ended_at', 'requested_slot_time']);

        $this->orderedKeys[$id] = $visits
            ->map(static fn (Visit $visit): int => (int) $visit->sort_key)
            ->all();

        $ranks = $visits
            ->map(fn (Visit $visit): RankState => new RankState(
                slotPosition: $this->calculator->slotPositionOf((int) $visit->sort_key, $maxPatients),
                isCompleted: $visit->status === 'completed',
                endedAt: $visit->ended_at === null ? null : CarbonImmutable::parse($visit->ended_at),
                isInProgress: $visit->status === 'in_progress',
                // ->setTimezone($timezone): `requested_slot_time` round-trips
                // through the database normalized to UTC (see
                // BookingService::create()'s `->utc()` note) — an absolutely
                // correct instant, but displayed in UTC unless converted
                // back. Every other Carbon value flowing through this
                // recurrence (`plannedStart`, `now`, a route c nominal) is
                // already clinic-timezone-aware; leaving this one alone would
                // make `cascadingStartTimes()`'s returned value inconsistent
                // in display timezone depending on which term happened to
                // win the `max()` — harmless for arithmetic (`getTimestamp()`
                // is offset-independent) but corrupts any caller that
                // compares two `expected_time` values as ISO8601 strings
                // rather than as instants.
                requestedSlotTime: $visit->requested_slot_time === null
                    ? null
                    : CarbonImmutable::parse($visit->requested_slot_time)->setTimezone($timezone),
            ))
            ->all();

        $plannedStart = $this->schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $session->clinic?->timezone,
        );
        $now = CarbonImmutable::now($session->clinic?->timezone ?: config('app.timezone'));

        // Decision A (2026-09-21, product-owner approved — supersedes the
        // former §9.1(a) "out of scope" conclusion): while the session has
        // not been started, every appointment's published Expected Time must
        // incorporate the session's *live*, growing pre-start delay, not stay
        // pinned at its nominal time. `accumulated_delay_seconds` is always 0
        // before Start (nothing writes it until SessionLifecycleService::start()
        // freezes it), so the flat term fed to an ordinary forward-search rank
        // is the live `preStartDelayMinutes()` value instead, and a virtual
        // rank-0 predecessor (`effective_finish(0) = plannedStart + that same
        // live delay`) is what lets the cascade reach a directed/gap-inserted
        // rank 1 — the one case a flat term alone cannot, since §12.2b
        // deliberately excludes Δ from such a rank's own `nominal`. Post-Start,
        // both are exactly today's behaviour: the frozen `accumulated_delay_seconds`
        // and no virtual predecessor (null).
        $isStarted = $session->actual_started_at !== null;

        $delaySeconds = $isStarted
            ? (int) $session->accumulated_delay_seconds
            : $this->delay->preStartDelayMinutes($plannedStart, $now) * 60;

        // Seeded only when there is genuine live delay to propagate — for a
        // future-dated or just-reached session with nothing elapsed yet
        // ($delaySeconds === 0), this reproduces exactly the pre-Decision-A
        // "no predecessor" behaviour rather than introducing a same-valued
        // but structurally different seed (`plannedStart` instead of `null`)
        // into every unstarted session, including ones with no live delay at
        // all to report.
        $initialEffectiveFinish = ($isStarted || $delaySeconds === 0)
            ? null
            : $plannedStart->addSeconds($delaySeconds);

        $this->cascadingStarts[$id] = $this->calculator->cascadingStartTimes(
            $plannedStart,
            $session->consultationDurationMinutes(),
            $delaySeconds,
            $ranks,
            $now,
            $initialEffectiveFinish,
        );
    }
}

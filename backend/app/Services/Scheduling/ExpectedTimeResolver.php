<?php

namespace App\Services\Scheduling;

use App\Enums\VisitStatus;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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

    /**
     * Effective finish per rank, indexed like `$cascadingStarts`.
     *
     * @var array<int, list<CarbonImmutable>>
     */
    private array $cascadingFinishes = [];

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

        // Spec v11 §10 — a patient examined out of turn released their place
        // and is in the room: nothing is expected of them any more, and the
        // time of the place they left belongs to whoever takes it.
        if ($visit->place_released_at !== null) {
            return null;
        }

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
        return $this->publishedStart($expectedTime, $sortKey, $session);
    }

    /**
     * A key with **no slot at all** — appended past the end of the
     * placement map (§8.3.1) — has no such promise to keep: its published
     * time is pure queue rank, which says nothing about elapsed real
     * time. For a nearly empty session that rank is deliberately early
     * (§12's own rationale), but it must never be earlier than the
     * moment a patient could actually be seen. Flooring only this case
     * at "now" is safe under §12.6: "now" only ever advances, so
     * max(rank_time, now) can only stay the same or grow.
     */
    private function publishedStart(CarbonImmutable $expectedTime, int $sortKey, SessionVisit $session): CarbonImmutable
    {
        if ($this->calculator->slotPositionOf($sortKey, (int) $session->max_patients) !== null) {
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
     * Scheduling Spec §12.2a (v8) — the cascade's input for one place.
     *
     * The live occupant, if any, supplies the state. With none, the place is a
     * hole: not completed, not in progress, and still one rank, so it holds a
     * consultation duration until someone takes it and nobody behind it moves
     * earlier (§12.6, §13).
     *
     * @param  Collection<int, Visit>  $rows  Every row on this key, live or vacated.
     */
    private function rankStateFor(Collection $rows, int $key, int $maxPatients, string $timezone): RankState
    {
        $occupant = $rows->first(static fn (Visit $visit): bool => $visit->holdsItsPlace());

        // ->setTimezone($timezone): `requested_slot_time` round-trips through
        // the database normalized to UTC (see BookingService::create()'s
        // `->utc()` note) — an absolutely correct instant, but displayed in UTC
        // unless converted back. Every other Carbon value flowing through the
        // recurrence (`plannedStart`, `now`, a route c nominal) is already
        // clinic-timezone-aware; leaving this one alone would make
        // `cascadingStartTimes()`'s returned value inconsistent in display
        // timezone depending on which term happened to win the `max()`.
        //
        // The latest literal time on the place wins: a hole's baseline must not
        // drop when a route (c) booking takes it over (§12.6).
        $requested = $rows
            ->map(static fn (Visit $visit): ?CarbonImmutable => $visit->requested_slot_time === null
                ? null
                : CarbonImmutable::parse($visit->requested_slot_time)->setTimezone($timezone))
            ->filter()
            ->sortByDesc(static fn (CarbonImmutable $time): int => $time->getTimestamp())
            ->first();

        return new RankState(
            slotPosition: $this->calculator->slotPositionOf($key, $maxPatients),
            isCompleted: $occupant?->status === 'completed',
            endedAt: $occupant?->ended_at === null ? null : CarbonImmutable::parse($occupant->ended_at),
            isInProgress: $occupant?->status === 'in_progress',
            requestedSlotTime: $requested,
            flatBaselineAlsoApplies: $requested !== null
                && $rows->contains(static fn (Visit $visit): bool => $visit->requested_slot_time === null),
            hasOpenOccupant: $occupant !== null && $occupant->status !== VisitStatus::Completed->value,
        );
    }

    /**
     * The consultations held by patients examined out of turn (Spec v11 §10).
     * They hold no place, so the ranks above cannot represent them, yet each
     * one takes the room for as long as it lasts.
     *
     * Read from the rows of the same query as the ranks: such a patient keeps
     * their `sort_key` as the memory of the place they left, which is what puts
     * them in it. A row that never started a consultation holds no time.
     *
     * @param  Collection<int, Visit>  $visits
     * @return list<OutOfQueueConsultation>
     */
    private function outOfQueueConsultationsIn(Collection $visits, string $timezone): array
    {
        return $visits
            ->filter(static fn (Visit $visit): bool => $visit->place_released_at !== null && $visit->started_at !== null)
            ->map(static fn (Visit $visit): OutOfQueueConsultation => new OutOfQueueConsultation(
                startedAt: CarbonImmutable::parse($visit->started_at)->setTimezone($timezone),
                endedAt: $visit->ended_at === null ? null : CarbonImmutable::parse($visit->ended_at)->setTimezone($timezone),
                isInProgress: $visit->status === VisitStatus::InProgress->value,
            ))
            ->values()
            ->all();
    }

    /**
     * Each key's effective finish — when the place stops holding the queue back.
     * With `startTimesByKey()` it gives the windows a typed clock time is
     * located among (Spec §8.3, v10).
     *
     * @return array<int, CarbonImmutable>
     */
    public function finishTimesByKey(SessionVisit $session): array
    {
        $this->loadSessionState($session);

        $id = (int) $session->id;

        return array_combine($this->orderedKeys[$id], $this->cascadingFinishes[$id]);
    }

    /**
     * Each key's cascaded start time — the Expected Time of whoever holds that
     * place, or would hold it. This is what lets the forward search tell a
     * vacated place that is still ahead from one whose time has gone, using the
     * time patients are actually shown rather than the undelayed grid.
     *
     * @return array<int, CarbonImmutable>
     */
    public function startTimesByKey(SessionVisit $session): array
    {
        $this->loadSessionState($session);

        $id = (int) $session->id;

        return array_combine($this->orderedKeys[$id], $this->cascadingStarts[$id]);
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

        $timeline = $this->timelineOf($session, $this->keyedVisitsOf($session));

        $this->orderedKeys[$id] = $timeline['keys'];
        $this->cascadingStarts[$id] = $timeline['starts'];
        $this->cascadingFinishes[$id] = $timeline['finishes'];
    }

    /**
     * The session's appointments that hold a place in the queue order, as the
     * cascade reads them.
     *
     * @return Collection<int, Visit>
     */
    private function keyedVisitsOf(SessionVisit $session): Collection
    {
        return $session->visits()
            ->whereNotNull('sort_key')
            ->orderBy('sort_key')
            ->get(['sort_key', 'status', 'started_at', 'ended_at', 'requested_slot_time', 'place_released_at']);
    }

    /**
     * Scheduling Spec v12 §8.4 — the Expected Time each place would publish if a
     * booking took it now, for the available-slots list.
     *
     * The same cascade the queue is published by, run once per place with one
     * more appointment in it: an occupant of that place, booked and waiting,
     * carrying the time it would be promised (`$promisedByKey`). So the time the
     * employee is shown is the time the booking is then published at — not
     * `nominal + Δ`, which ignores a predecessor pushing the place later.
     *
     * Never memoised: it reads the session as it is at this moment.
     *
     * @param  array<int, CarbonImmutable|null>  $promisedByKey  place key => the literal time
     *                                                           the booking would store (§12.2b), or null
     * @return array<int, CarbonImmutable> place key => start
     */
    public function startsIfBooked(SessionVisit $session, array $promisedByKey): array
    {
        $visits = $this->keyedVisitsOf($session);
        $starts = [];

        foreach ($promisedByKey as $key => $promised) {
            // `->utc()` exactly as BookingService writes it: the datetime cast keeps
            // the digits it is given, so the instant must already be in UTC.
            $occupant = (new Visit)->forceFill([
                'sort_key' => $key,
                'status' => VisitStatus::Booked->value,
                'requested_slot_time' => $promised?->utc(),
            ]);

            $timeline = $this->timelineOf($session, $visits->concat([$occupant])->sortBy('sort_key')->values());

            $starts[$key] = $this->publishedStart(
                $timeline['starts'][array_search($key, $timeline['keys'], true)],
                $key,
                $session,
            );
        }

        return $starts;
    }

    /**
     * The cascade over a set of appointments: one rank per place, in queue
     * order, with each rank's start and effective finish.
     *
     * @param  Collection<int, Visit>  $visits  Ordered by `sort_key`.
     * @return array{keys: list<int>, starts: list<CarbonImmutable>, finishes: list<CarbonImmutable>}
     */
    private function timelineOf(SessionVisit $session, Collection $visits): array
    {
        $maxPatients = (int) $session->max_patients;
        $timezone = $session->clinic?->timezone ?: config('app.timezone');

        // Spec §12.2a (v8) — one rank per *place*. Rows sharing a key (a
        // vacated visit and whoever took its place) are one rank, never two:
        // counting each row consumed a full duration per ghost row.
        $places = $visits->groupBy(static fn (Visit $visit): int => (int) $visit->sort_key);

        $keys = $places->keys()->map(static fn ($key): int => (int) $key)->values()->all();

        $ranks = $places
            ->map(fn (Collection $rows, int $key): RankState => $this->rankStateFor($rows, $key, $maxPatients, $timezone))
            ->values()
            ->all();

        $plannedStart = $this->schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $session->clinic?->timezone,
        );
        $now = CarbonImmutable::now($session->clinic?->timezone ?: config('app.timezone'));

        // Spec §12.3a (v9, supersedes Decision A's flat live delay). The delay
        // a session accrues before its doctor starts is **not** added to every
        // appointment. It is the finish of a virtual predecessor
        // (`S + startFloorDelaySeconds()`): the first appointment cannot begin
        // before it, and the cascade carries the lateness to whoever that
        // overlaps and no further. An appointment whose own time is still ahead
        // therefore keeps it until the clock gets there.
        //
        // The same floor applies after Start (the delay frozen then), so nothing
        // published jumps at the instant of starting. Only genuine interruptions
        // (§14.2) stay flat.
        //
        // Null when there is nothing to hold back — a future-dated or
        // just-reached session — which is exactly "no predecessor".
        $floorSeconds = $this->delay->startFloorDelaySeconds($session, $plannedStart, $now);

        $initialEffectiveFinish = $floorSeconds === 0
            ? null
            : $plannedStart->addSeconds($floorSeconds);

        // Spec v11 §12.2a — a patient examined out of turn occupies no rank but
        // does occupy the room, so whoever is waiting cannot start before the
        // doctor is free of them. Derived here, like everything else, and
        // stored nowhere.
        $roomBusyUntil = $this->calculator->roomBusyUntil(
            $this->outOfQueueConsultationsIn($visits, $timezone),
            $session->consultationDurationMinutes(),
            $now,
        );

        $timeline = $this->calculator->cascadingTimeline(
            $plannedStart,
            $session->consultationDurationMinutes(),
            $this->delay->interruptionDelaySeconds($session, $plannedStart),
            $ranks,
            $now,
            $initialEffectiveFinish,
            $roomBusyUntil,
        );

        return ['keys' => $keys, 'starts' => $timeline['starts'], 'finishes' => $timeline['finishes']];
    }
}

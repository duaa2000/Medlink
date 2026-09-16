<?php

namespace App\Services\Scheduling;

use App\Models\SessionVisit;
use App\Models\Visit;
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
 */
class ExpectedTimeResolver
{
    /**
     * Ordered internal keys per session id.
     *
     * @var array<int, list<int>>
     */
    private array $orderedKeys = [];

    public function __construct(
        private readonly ExpectedTimeCalculator $calculator,
        private readonly SessionSchedule $schedule,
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

        $expectedTime = $this->calculator->forKey(
            $this->schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            ),
            $session->consultationDurationMinutes(),
            (int) $session->accumulated_delay_seconds,
            $this->orderedKeysFor($session),
            $sortKey,
            $maxPatients,
        );

        if ($expectedTime === null) {
            return null;
        }

        // An ordinary in-map slot deliberately keeps publishing its nominal
        // schedule time even while real "now" has moved past it — that is
        // what lets a not-yet-started session show its planned 09:00 rather
        // than something that looks like an examination is already underway
        // (§21.10; the client combines this with the session's separate
        // `is_started`/`delay_minutes`). Flooring that at "now" would be
        // wrong, and would also hide genuine Delta changes from the
        // queue-shift diff (RealtimeNotifier), which relies on this value
        // moving only when the schedule itself actually changes.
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
        $id = (int) $session->id;

        return $this->orderedKeys[$id] ??= $session->visits()
            ->whereNotNull('sort_key')
            ->orderBy('sort_key')
            ->pluck('sort_key')
            ->map(static fn ($key): int => (int) $key)
            ->all();
    }
}

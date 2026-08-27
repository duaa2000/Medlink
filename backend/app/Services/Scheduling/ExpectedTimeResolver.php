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

        $rank = $this->calculator->rankOf($this->orderedKeysFor($session), (int) $visit->sort_key);

        if ($rank === null) {
            return null;
        }

        return $this->calculator->forRank(
            $this->schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            ),
            $session->consultationDurationMinutes(),
            (int) $session->accumulated_delay_seconds,
            $rank,
        );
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

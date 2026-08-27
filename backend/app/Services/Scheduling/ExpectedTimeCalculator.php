<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12 — derives Expected Time.
 *
 * ```
 * initial_expected_time(rank) = S + (rank − 1) × D
 * expected_time(rank)         = initial_expected_time(rank) + Δ
 * ```
 *
 * `S` is the session's **planned** start, never its actual one: a late doctor
 * shows up as `Δ`, not as a moved anchor, so the arithmetic stays stable.
 *
 * **Rank comes from the internal ordering key, never from `queue_number` and
 * never from Expected Time itself** (§12.7 rule 7). Position is computed first,
 * from the key; the time is computed from position, never the reverse.
 *
 * **Cancelled and no-show appointments keep their place in the ranking.** This
 * is not an oversight — it is what stops a cancellation pulling everyone behind
 * it forward (§11, §13). Their slot becomes an unfilled gap in time, exactly as
 * the queue-number sequence keeps a gap.
 *
 * **Nothing here is stored.** Expected Time is derived on read (§12), and no
 * `published_expected_time` column exists (§20.2 F5). The never-earlier rule
 * (§12.6) holds structurally rather than by comparison against a stored value:
 * `Δ` never decreases (§12.3), a booking's rank never decreases because nobody
 * is renumbered or re-keyed and cancellations leave their slot occupied, and
 * `D` is frozen per session (§12.1). A function that is non-decreasing in both
 * arguments, fed arguments that never decrease, cannot produce a smaller result.
 *
 * Pure: no I/O, no storage, no ambient clock.
 */
class ExpectedTimeCalculator
{
    public function forRank(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        int $rank,
    ): CarbonImmutable {
        return $plannedStart
            ->addMinutes(($rank - 1) * $durationMinutes)
            ->addSeconds($delaySeconds);
    }

    /**
     * The end time the schedule assumed for the appointment at `$rank` — the
     * baseline §12.2 measures a completion against.
     *
     * One consultation duration after its Expected Time, so a consultation that
     * starts on time and runs for exactly `D` produces no slip at all.
     */
    public function assumedEndFor(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        int $rank,
    ): CarbonImmutable {
        return $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $rank)
            ->addMinutes($durationMinutes);
    }

    /**
     * The 1-based rank of `$sortKey` among the session's ordered keys, or null
     * when the key is not among them.
     *
     * @param  list<int>  $orderedSortKeys  Ascending, and including cancelled and
     *                                      no-show appointments — see the class note.
     */
    public function rankOf(array $orderedSortKeys, int $sortKey): ?int
    {
        $index = array_search($sortKey, $orderedSortKeys, true);

        return $index === false ? null : $index + 1;
    }

    /**
     * Expected Time for every key in the session, keyed by sort key.
     *
     * @param  list<int>  $orderedSortKeys  Ascending.
     * @return array<int, CarbonImmutable>
     */
    public function forSession(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        array $orderedSortKeys,
    ): array {
        $times = [];

        foreach (array_values($orderedSortKeys) as $index => $sortKey) {
            $times[$sortKey] = $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $index + 1);
        }

        return $times;
    }
}

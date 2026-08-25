<?php

namespace App\Services\Scheduling;

use App\Enums\DistributionLabel;
use InvalidArgumentException;

/**
 * Scheduling Spec §6.3 / §6.3.1 — the deterministic Advance/Daily distribution.
 *
 * Given the actual number of Advance appointments (`$advanceCount`) and the
 * allowed number of Daily appointments (Daily Capacity, `$dailyCapacity`),
 * this returns which of the `$advanceCount + $dailyCapacity` positions are
 * Advance-eligible versus Daily-eligible in the session's distribution
 * pattern — spread across the whole range so Advance is never given the
 * first N consecutive positions (invariant 11).
 *
 * Pure and deterministic: the same two inputs always produce the same
 * labelling. No randomness, no dependence on wall-clock time, no I/O.
 *
 * This calculator answers ONE question — position eligibility — and nothing
 * else. It does not assign `queue_number`, does not compute `sort_key`, does
 * not touch Expected Time, and does not read or write the database. Callers
 * turn this labelling into actual assignments when a booking claims a
 * position (Spec §4, §8.3).
 */
class DistributionCalculator
{
    /**
     * @return array<int, DistributionLabel> 1-indexed position => label,
     *                                       covering exactly `$advanceCount + $dailyCapacity` positions.
     */
    public function distribute(int $advanceCount, int $dailyCapacity): array
    {
        if ($advanceCount < 0 || $dailyCapacity < 0) {
            throw new InvalidArgumentException(
                'Advance count and Daily capacity must both be zero or positive.'
            );
        }

        $total = $advanceCount + $dailyCapacity;

        if ($total === 0) {
            return [];
        }

        // Spec §6.3, special case: zero Advance appointments -> every
        // position is Daily.
        if ($advanceCount === 0) {
            return $this->allDaily($total);
        }

        // Spec §6.3, special case: exactly one Advance appointment -> placed
        // at the session midpoint (by planned duration, Spec §7.2's basis),
        // not wherever the general formula would happen to put it. The
        // general formula does NOT reduce to this case: for A=1 it places
        // the single Advance position at the tail of the range, not the
        // middle, so this must be handled explicitly rather than assumed.
        if ($advanceCount === 1) {
            return $this->singleAdvanceAtMidpoint($total);
        }

        return $this->generalCase($advanceCount, $total);
    }

    /**
     * @return array<int, DistributionLabel>
     */
    private function allDaily(int $total): array
    {
        $labels = [];

        for ($position = 1; $position <= $total; $position++) {
            $labels[$position] = DistributionLabel::Daily;
        }

        return $labels;
    }

    /**
     * @return array<int, DistributionLabel>
     */
    private function singleAdvanceAtMidpoint(int $total): array
    {
        $labels = $this->allDaily($total);
        $midpoint = (int) ceil($total / 2);
        $labels[$midpoint] = DistributionLabel::Advance;

        return $labels;
    }

    /**
     * Scheduling Spec §6.3.1 — the approved general-case accumulator.
     *
     * label(p) = Advance iff floor(p * A / N) > floor((p-1) * A / N)
     *
     * The increments of floor(p * A / N) telescope from 0 at p=0 to A at
     * p=N, so this labels EXACTLY `$advanceCount` positions Advance and
     * exactly the rest Daily, for any `$advanceCount` <= `$total` — this is
     * not a heuristic that usually works, it is an exact identity. The
     * `floor` (integer division, truncating toward zero for non-negative
     * operands) is what implements "round so Daily receives the larger
     * share": a fractional boundary is resolved by staying Daily one step
     * longer before flipping to Advance.
     *
     * @return array<int, DistributionLabel>
     */
    private function generalCase(int $advanceCount, int $total): array
    {
        $labels = [];
        $previousThreshold = 0;

        for ($position = 1; $position <= $total; $position++) {
            $threshold = intdiv($position * $advanceCount, $total);

            $labels[$position] = $threshold > $previousThreshold
                ? DistributionLabel::Advance
                : DistributionLabel::Daily;

            $previousThreshold = $threshold;
        }

        return $labels;
    }
}

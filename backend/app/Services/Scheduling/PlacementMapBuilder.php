<?php

namespace App\Services\Scheduling;

use App\Enums\DistributionLabel;
use App\Models\SessionVisit;
use InvalidArgumentException;

/**
 * Scheduling Spec §6.3.2 — the session's placement map.
 *
 * Answers one question: which of the session's positions may an Advance
 * booking take, so that Advance spreads across the session instead of
 * clustering at the start (invariant 11).
 *
 * **It is anchored on configuration, not on arrivals.** `DistributionCalculator`
 * takes the Advance count as an input, so feeding it the *live* count would
 * relabel positions every time an Advance booking arrived — moving a position
 * already given to a patient, which invariant 5 forbids without exception. The
 * map is therefore built from the session's stored capacity and quota, which
 * are frozen once the session holds a booking, and is byte-identical every
 * time it is computed.
 *
 * **It reserves no capacity.** The map says where a permitted booking sits,
 * never whether it is permitted — that is decided by §7.7 and §18 before this
 * is consulted. In particular a Daily-labelled position sitting unclaimed
 * before the Daily window opens is not bookable by a patient, and an
 * Advance-labelled position nobody filled is claimable by a Daily booking
 * (§8.3), which is what reproduces `Daily Capacity = C − A` with no release
 * step (§6.1).
 *
 * Pure: no I/O, no storage, no clock.
 */
class PlacementMapBuilder
{
    public function __construct(private readonly DistributionCalculator $distribution) {}

    /**
     * @return array<int, DistributionLabel> 1-indexed position => label
     */
    public function forSession(SessionVisit $session): array
    {
        return $this->build($session->max_patients, $session->advance_booking_quota);
    }

    /**
     * @param  int  $maxPatients  Total Appointment Capacity `C` (§18.1). Mandatory:
     *                            the unlimited case was removed, because
     *                            `distribute(Q, C − Q)` has no value without `C`.
     * @param  int|null  $advanceQuota  Advance Quota `Q` (§18.1).
     * @return array<int, DistributionLabel>
     */
    public function build(int $maxPatients, ?int $advanceQuota): array
    {
        if ($maxPatients < 0) {
            throw new InvalidArgumentException('max_patients cannot be negative.');
        }

        // A null quota means no Advance ceiling is configured, so Advance is
        // bounded only by total capacity — the reading already implemented by
        // SessionCapacityCalculator::remainingAdvanceCapacity(), where a null
        // quota simply drops out of the ceiling comparison. Every position is
        // then Advance-eligible.
        $quota = $advanceQuota ?? $maxPatients;

        // Validation enforces `advance_booking_quota <= max_patients`, but the
        // column permits otherwise and older rows predate that rule. Clamping
        // keeps the map total-preserving rather than letting the calculator
        // produce more positions than the session has capacity for.
        $quota = max(0, min($quota, $maxPatients));

        return $this->distribution->distribute($quota, $maxPatients - $quota);
    }
}

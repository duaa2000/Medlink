<?php

namespace App\Services\Booking;

use App\Models\SessionVisit;
use App\Services\Sessions\SessionCapacityCalculator;

/**
 * Scheduling Spec §18 — decides what a booking may do about capacity.
 *
 * The divergence this class exists to enforce:
 *
 *  - A **patient** booking that would exceed capacity is **refused**. Patients
 *    have no override, and no client-supplied flag unlocks one (invariant 9).
 *  - A **staff** booking is **never refused** for capacity. It is warned about,
 *    with both current and resulting figures, and proceeds on explicit
 *    confirmation (§18.4, §9).
 *
 * Every count here must be taken **inside** the caller's session row lock. A
 * capacity read taken before the lock is worthless: another booking can land
 * between the read and the write, and the decision would be made against a
 * session that no longer exists in that state (§17, concurrency rule).
 */
class CapacityGuard
{
    public function __construct(private readonly SessionCapacityCalculator $capacity) {}

    /**
     * Capacity as it stands, and as it would stand with one more booking.
     */
    public function assess(SessionVisit $session): CapacityAssessment
    {
        $max = (int) $session->max_patients;
        $current = $this->capacity->activeCount($session);
        $resulting = $current + 1;

        return new CapacityAssessment(
            maxPatients: $max,
            currentActive: $current,
            currentOverCapacity: max(0, $current - $max),
            resultingActive: $resulting,
            resultingOverCapacity: max(0, $resulting - $max),
        );
    }

    /**
     * The value stamped onto the new Visit (§18.3).
     *
     * An immutable snapshot of the session's capacity state at the instant this
     * booking is created — `active including this booking > max_patients`. It is
     * never recalculated afterwards, and never changes when another visit is
     * cancelled, another is created, or `max_patients` is edited.
     */
    public function isOverCapacity(CapacityAssessment $assessment): bool
    {
        return $assessment->wouldExceed();
    }
}

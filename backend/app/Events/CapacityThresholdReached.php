<?php

namespace App\Events;

use App\Models\SessionVisit;
use App\Services\Booking\CapacityAssessment;

/**
 * A booking took a session to, or past, its planned capacity
 * (NOTIFICATION_SYSTEM_PLAN.md §2.2 S4).
 *
 * The one new domain event this feature introduces, and only because no
 * existing one carries capacity figures: VisitChanged says an appointment was
 * booked, never what that did to the session's headroom (§3.3).
 *
 * Purely informational. It reports a threshold that was crossed by a booking
 * already committed under the session lock — it gates nothing, refuses nothing,
 * and no listener may treat it as an opportunity to revise the booking. Patient
 * bookings over capacity are refused outright long before this, and staff ones
 * are confirmed explicitly (Scheduling Spec §18.4).
 *
 * Dispatched from inside BookingService's `DB::afterCommit()`, so the figures
 * describe a state that actually exists.
 */
final class CapacityThresholdReached
{
    public function __construct(
        public readonly SessionVisit $session,
        public readonly CapacityAssessment $assessment,
    ) {}
}

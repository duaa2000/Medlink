<?php

namespace App\Enums;

/**
 * Something that differs between what a staff member asked for and where the
 * booking would actually land (Scheduling Spec §8.4–§8.5).
 *
 * None of these is ever applied silently: the employee is told exactly what
 * will happen and the booking is created only after an explicit confirmation.
 */
enum PlacementAdjustment: string
{
    /**
     * The typed time falls outside the duty's positions altogether, so the
     * booking takes the next available position instead of the typed time.
     */
    case MovedToNextAvailable = 'moved_to_next_available';

    /**
     * Nothing is available, so the booking is added as an extra appointment
     * after the last one (Spec §8.3.1) instead of at the typed time.
     */
    case ExtraAppointmentOnDuty = 'extra_appointment_on_duty';

    /**
     * The typed time falls inside an appointment that is already there, so the
     * booking is placed right after it and published later than typed
     * (Spec §8.3, v10) — never in front of it, which would push a patient who
     * did not ask for that.
     */
    case PlacedAfterOverlap = 'placed_after_overlap';

    /**
     * An Advance booking would start at or after the planned end of the duty
     * (Spec §7.7). Staff may do that; patients may not.
     */
    case OutsideAdvanceWindow = 'outside_advance_window';
}

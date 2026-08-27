<?php

namespace App\Enums;

/**
 * Scheduling Spec §2 — the `advance`/`daily` classification stored on
 * `visits.booking_channel`.
 *
 * Determined by *when* a booking is created relative to the Daily window
 * (§7.7), never by who created it: a staff-entered booking is not
 * automatically Daily (invariant 3). Used for counting and reporting only —
 * it never affects queue order (invariant 2).
 *
 * Not to be confused with `DistributionLabel`, which says which channel *may*
 * claim a position in the placement map. That is a property of the pattern;
 * this is a property of a booking.
 */
enum BookingChannel: string
{
    case Advance = 'advance';
    case Daily = 'daily';
}

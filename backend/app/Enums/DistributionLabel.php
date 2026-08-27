<?php

namespace App\Enums;

/**
 * Scheduling Spec §6.3 — which channel a distribution position is eligible for.
 *
 * This is a scheduling-pattern label, produced once by `DistributionCalculator`
 * when the session's placement map is computed (Spec §6.3.2), from the
 * session's configured capacity and Advance quota rather than from live
 * booking counts. It is distinct from a `Visit`'s own `booking_channel`
 * column (Spec §2, "booking channel"): the position label says which channel
 * *may* claim that position in the pattern; a visit's `booking_channel` says
 * which channel *that specific booking* was classified into, based on when it
 * was created relative to the Daily window (Spec §4 step 2). Never conflate
 * the two, and never let this label determine a visit's `booking_channel`.
 */
enum DistributionLabel: string
{
    case Advance = 'advance';
    case Daily = 'daily';
}

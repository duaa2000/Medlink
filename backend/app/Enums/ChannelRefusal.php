<?php

namespace App\Enums;

/**
 * Why a booking cannot be classified into a channel, and so cannot proceed.
 *
 * These are business-rule outcomes rather than validation failures, and each
 * maps to a distinct message the caller owes the user — so they are enumerated
 * rather than returned as free text.
 */
enum ChannelRefusal: string
{
    /** Spec §7.7: the session date has already passed. */
    case SessionDateInPast = 'session_date_in_past';

    /**
     * Spec §7.7 + invariant 16. The strongest of these: a patient may never
     * create a Daily booking before the window opens, so when Advance is also
     * exhausted there is no route left. The caller should say when the window
     * opens rather than implying capacity is being held.
     */
    case DailyWindowNotYetOpen = 'daily_window_not_yet_open';

    /** Spec §7.7: no patient-facing route remains today; staff may still add. */
    case DailyWindowClosed = 'daily_window_closed';

    /** Spec §18.1: bounded by the Advance quota and by total capacity. */
    case NoAdvanceCapacityRemaining = 'no_advance_capacity_remaining';

    /** Spec §6.1: Daily Capacity is exhausted. */
    case NoDailyCapacityRemaining = 'no_daily_capacity_remaining';
}

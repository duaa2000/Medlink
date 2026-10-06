<?php

namespace App\Enums;

/**
 * Why a booking cannot be placed, once it is already permitted by channel and
 * capacity. Distinct from `ChannelRefusal`: these are about *where* it would
 * sit, not *whether* it may exist.
 */
enum PlacementRefusal: string
{
    /**
     * Spec §8.5: at most 3 gap insertions may sit between the same two
     * originally-adjacent appointments. A 4th fails outright — it is never
     * silently placed elsewhere and never force-allowed.
     */
    case GapFull = 'gap_full';

    /**
     * Spec §8.4: the forward-only search found no unclaimed position at or
     * after now. Every remaining position is either claimed or already past,
     * and no patient is ever given an Expected Time in the past.
     */
    case NoForwardPositionAvailable = 'no_forward_position_available';

    /**
     * Spec §8.4 corollary, extended to route (a): an explicit requested time
     * that has already elapsed is refused outright rather than silently
     * placed on the nearest gap or slot — the caller asked for a specific
     * clock time, and a different one must never be substituted without their
     * knowledge. Automatic placement (no requested time) is unaffected: the
     * forward search already skips elapsed positions on its own.
     */
    case RequestedTimeInPast = 'requested_time_in_past';

    /**
     * Spec §8.4, §8.5: an explicit requested time before the duty effectively
     * starts — the planned start while it has not started, `actual_started_at`
     * once it has (strictly after). Refused outright, like a time already past.
     */
    case RequestedTimeBeforeSessionStart = 'requested_time_before_session_start';

    /**
     * Spec v12 §8.4 (route (c′)): the place the employee chose from the offered
     * list is no longer one a booking may take — someone else took it, its time
     * has passed, or it was never offered for this session. Nothing is created;
     * the employee picks again from a fresh list.
     */
    case ChosenPlaceUnavailable = 'chosen_place_unavailable';
}

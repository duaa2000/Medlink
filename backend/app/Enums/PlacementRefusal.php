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
}

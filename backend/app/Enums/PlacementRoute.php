<?php

namespace App\Enums;

/**
 * Scheduling Spec §8.3 — the three routes by which a booking takes its place.
 *
 * They are deliberately distinct: only gap insertion is subject to the
 * 3-per-gap cap (§8.5), and only a slot claim yields a `queue_number` at
 * creation (§5). Conflating them is the mistake §8.3 exists to prevent.
 */
enum PlacementRoute: string
{
    /** Route (a). Between two appointments that already hold keys. Capped. */
    case GapInsertion = 'gap_insertion';

    /** Route (b). A staff-supplied time landing on an unclaimed position. */
    case DirectedSlotClaim = 'directed_slot_claim';

    /** Route (c). No time given, or an elapsed one: first free position from now. */
    case ForwardSlotClaim = 'forward_slot_claim';

    /**
     * Route (c), staff only (Spec §8.3.2, v8): the place a cancelled insertion
     * left behind. It takes that place's key and, like every insertion, no
     * number; it creates no new key, so it does not use the 3-per-gap cap.
     */
    case VacatedInsertionReuse = 'vacated_insertion_reuse';
}

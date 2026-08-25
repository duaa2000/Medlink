<?php

namespace App\Services\Scheduling;

use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;

/**
 * The outcome of asking where a booking should sit.
 *
 * Returned rather than thrown because a full gap and an exhausted session are
 * ordinary business outcomes the caller must report to a person, not
 * exceptional conditions — and each carries a distinct message. Returning null
 * would discard which of them happened.
 */
final class PlacementResult
{
    private function __construct(
        public readonly ?PlacementRoute $route,
        public readonly ?int $position,
        public readonly ?int $sortKey,
        public readonly ?int $queueNumber,
        public readonly ?PlacementRefusal $refusal,
    ) {}

    /**
     * Spec §8.4 step 4: a slot claim takes a numbered position nobody holds, so
     * the `queue_number` is that position and is issued immediately (§5).
     */
    public static function slotClaim(PlacementRoute $route, int $position, int $sortKey): self
    {
        return new self($route, $position, $sortKey, $position, null);
    }

    /**
     * Spec §8.5 step 5: an insertion sits *between* two numbered positions and
     * so has no number of its own to take. It receives one when called. The
     * null is the point of this case, not an omission.
     */
    public static function gapInsertion(int $sortKey): self
    {
        return new self(PlacementRoute::GapInsertion, null, $sortKey, null, null);
    }

    public static function refused(PlacementRefusal $refusal): self
    {
        return new self(null, null, null, null, $refusal);
    }

    public function isPlaced(): bool
    {
        return $this->refusal === null;
    }
}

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
    /**
     * @param  list<PlacementAdjustment>  $adjustments  What differs from the
     *                                                  request; see the enum.
     */
    private function __construct(
        public readonly ?PlacementRoute $route,
        public readonly ?int $position,
        public readonly ?int $sortKey,
        public readonly ?int $queueNumber,
        public readonly ?PlacementRefusal $refusal,
        public readonly array $adjustments = [],
    ) {}

    /**
     * Spec §8.4 step 4: a slot claim takes a numbered position nobody holds, so
     * the `queue_number` is that position and is issued immediately (§5).
     *
     * That holds for a position a cancelled, no-show or postponed-away visit
     * left behind too (v8, §8.3.2): the vacated visit released its number, so
     * the place's own number goes to its next occupant.
     */
    public static function slotClaim(PlacementRoute $route, int $position, int $sortKey): self
    {
        return new self($route, $position, $sortKey, $position, null);
    }

    /**
     * Spec §8.3.2 (v8): a staff booking takes the place a cancelled insertion
     * left. It has no position and no number of its own, exactly like the
     * insertion it replaces (§8.5 step 5).
     */
    public static function vacatedInsertionReuse(int $sortKey): self
    {
        return new self(PlacementRoute::VacatedInsertionReuse, null, $sortKey, null, null);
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

    /**
     * The same placement, carrying what differs from the request. The caller —
     * the one holding the confirmation flow — decides whether to ask the
     * employee; this class only records the fact.
     *
     * @param  list<PlacementAdjustment>  $adjustments
     */
    public function withAdjustments(array $adjustments): self
    {
        return new self($this->route, $this->position, $this->sortKey, $this->queueNumber, $this->refusal, $adjustments);
    }

    public function isPlaced(): bool
    {
        return $this->refusal === null;
    }
}

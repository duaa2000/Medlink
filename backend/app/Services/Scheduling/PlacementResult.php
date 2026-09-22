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
        public readonly ?self $proposedAlternative = null,
    ) {}

    /**
     * Spec §8.4 step 4: a slot claim takes a numbered position nobody holds, so
     * the `queue_number` is that position and is issued immediately (§5).
     *
     * `$queueNumber` defaults to `$position`, true for every slot claim before
     * v7. **v7 §8.3 (proposed) is the one exception**: a route (c) claim onto a
     * position vacated by a `cancelled`/`no_show`/postponed-away visit still
     * takes that position's own key and clock time, but not its number — the
     * vacated visit keeps permanent, exclusive claim to it (`v_sv_qn_uq`,
     * invariant 10, §20.3 G5). The caller passes a genuinely fresh number in
     * that case, computed the same way §8.3.1's append-past-the-map already
     * does.
     */
    public static function slotClaim(PlacementRoute $route, int $position, int $sortKey, ?int $queueNumber = null): self
    {
        return new self($route, $position, $sortKey, $queueNumber ?? $position, null);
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
     * Spec §8.4a (v7, proposed) — the requested position's own nominal time has
     * already elapsed through accumulated schedule drift, but a real,
     * not-yet-passed alternative exists nearby. Neither placed nor refused:
     * the caller must show `$alternative` and receive an explicit confirmation
     * before anything is created. Never returned for a literal requested time
     * that is itself already in the past — that stays a hard refusal, decided
     * before `PositionClaimService` is even reached.
     */
    public static function proposedAlternative(self $alternative): self
    {
        return new self(null, null, null, null, null, $alternative);
    }

    public function isPlaced(): bool
    {
        return $this->refusal === null && $this->proposedAlternative === null;
    }

    public function needsConfirmation(): bool
    {
        return $this->proposedAlternative !== null;
    }
}

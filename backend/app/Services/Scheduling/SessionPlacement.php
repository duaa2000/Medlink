<?php

namespace App\Services\Scheduling;

use App\Enums\DistributionLabel;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8 — an immutable snapshot of one session's placement state,
 * as the claim logic needs to see it.
 *
 * Deliberately holds primitives rather than models: the claim decision is pure
 * arithmetic over the map, the clock, and the keys already taken, so keeping
 * the database out of it lets the rules be tested exhaustively and cheaply.
 * The caller reads the session and its visits once and hands the result here.
 *
 * Internal keys are canonical multiples of `KEY_STEP`: position `p` owns key
 * `p * 1000` (§8.2). A key that is *not* a multiple is a gap insertion sitting
 * between two positions, which is how insertions are told apart from claims
 * without storing a flag.
 */
final class SessionPlacement
{
    /** Spec §8.2 — fixed, not configurable per session. */
    public const KEY_STEP = 1000;

    /**
     * @param  array<int, DistributionLabel>  $map  1-indexed position => label
     * @param  list<int>  $claimedKeys  Internal keys ever issued in this session —
     *                                  live or vacated (`cancelled`/`no_show`/
     *                                  postponed-away). Used everywhere a key must
     *                                  never be reused: gap-cap counting, route (b)
     *                                  directed claims, and append-past-the-map
     *                                  sizing (§8.3.1).
     * @param  list<int>|null  $liveClaimedKeys  Keys held by a *live* visit only —
     *                                           `cancelled`/`no_show`/postponed-away
     *                                           excluded. Used solely by route (c)'s
     *                                           forward search (v7 §8.3), so a
     *                                           vacated position is available there
     *                                           and there only. Defaults to
     *                                           `$claimedKeys` when omitted, which
     *                                           reproduces the pre-v7 behaviour
     *                                           exactly.
     * @param  int  $highestIssuedQueueNumber  The highest `queue_number` this
     *                                          session has ever handed out, live
     *                                          or vacated — never derived from
     *                                          `claimedKeys`. A vacated-slot
     *                                          reuse (v7 §8.3, proposed) or a
     *                                          past-the-map append (§8.3.1)
     *                                          hands out a number for a position
     *                                          that is *not* itself a fresh
     *                                          canonical key, so `claimedKeys`
     *                                          alone cannot tell a second such
     *                                          booking in the same session that
     *                                          the number is already spoken for.
     */
    public function __construct(
        public readonly CarbonImmutable $plannedStart,
        public readonly int $durationMinutes,
        public readonly array $map,
        public readonly array $claimedKeys = [],
        public readonly ?array $liveClaimedKeys = null,
        public readonly int $highestIssuedQueueNumber = 0,
    ) {}

    public function positionCount(): int
    {
        return count($this->map);
    }

    public function keyFor(int $position): int
    {
        return $position * self::KEY_STEP;
    }

    /**
     * Spec §12.1 — `nominal_time(p) = S + (p − 1) × D`, anchored on the
     * **planned** start. Accumulated delay is applied later, when Expected Time
     * is derived; placement itself works on the undelayed schedule so that a
     * running-late session does not change where a booking lands.
     */
    public function nominalTimeFor(int $position): CarbonImmutable
    {
        return $this->plannedStart->addMinutes(($position - 1) * $this->durationMinutes);
    }

    public function isPositionClaimed(int $position): bool
    {
        return in_array($this->keyFor($position), $this->claimedKeys, true);
    }

    /**
     * v7 §8.3 (proposed) — whether route (c)'s forward search may take this
     * position: unclaimed, or claimed only by a visit that is no longer live.
     *
     * Deliberately distinct from `isPositionClaimed()`, which everything else
     * (route (b) directed claims, the gap-insertion cap, §8.3.1's append
     * sizing) continues to use unchanged — this method exists solely to widen
     * where route (c) is permitted to look, never to change what counts as
     * "claimed" for any other purpose.
     */
    public function isPositionAvailableForForwardSearch(int $position): bool
    {
        $live = $this->liveClaimedKeys ?? $this->claimedKeys;

        return ! in_array($this->keyFor($position), $live, true);
    }

    public function labelFor(int $position): ?DistributionLabel
    {
        return $this->map[$position] ?? null;
    }

    /**
     * The position whose nominal window contains `$time`, or null when the time
     * falls outside the session's positions entirely.
     *
     * Windows are half-open — `[nominal(p), nominal(p) + D)` — so a time landing
     * exactly on a position's nominal time belongs to that position rather than
     * to the one before it.
     */
    public function positionAt(CarbonImmutable $time): ?int
    {
        if ($this->durationMinutes <= 0 || $time->lessThan($this->plannedStart)) {
            return null;
        }

        // Timestamp arithmetic rather than diffInMinutes(): that helper's
        // return type and sign have varied across Carbon majors, and placement
        // must not depend on which one is installed.
        $elapsedMinutes = intdiv($time->getTimestamp() - $this->plannedStart->getTimestamp(), 60);
        $position = intdiv($elapsedMinutes, $this->durationMinutes) + 1;

        return $position >= 1 && $position <= $this->positionCount() ? $position : null;
    }

    /**
     * Keys already sitting strictly inside the canonical gap that follows
     * `$position` — that is, the gap insertions between originally-adjacent
     * positions `$position` and `$position + 1`.
     *
     * @return list<int>
     */
    public function insertionKeysAfter(int $position): array
    {
        $low = $this->keyFor($position);
        $high = $low + self::KEY_STEP;

        $inside = array_values(array_filter(
            $this->claimedKeys,
            static fn (int $key): bool => $key > $low && $key < $high,
        ));

        sort($inside);

        return $inside;
    }
}

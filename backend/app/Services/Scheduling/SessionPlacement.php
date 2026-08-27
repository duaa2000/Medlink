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
     * @param  list<int>  $claimedKeys  Internal keys already held by active bookings
     */
    public function __construct(
        public readonly CarbonImmutable $plannedStart,
        public readonly int $durationMinutes,
        public readonly array $map,
        public readonly array $claimedKeys = [],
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

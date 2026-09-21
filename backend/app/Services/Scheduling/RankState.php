<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12.2a (v7, proposed) — one appointment's contribution to the
 * cascading recurrence: everything `ExpectedTimeCalculator::cascadingStartTimes()`
 * needs to know about the appointment at one rank, and nothing more.
 *
 * Deliberately a plain snapshot rather than a `Visit` — the calculator stays
 * pure and DB-agnostic (see its class docblock), so it takes exactly the
 * primitives its arithmetic needs.
 */
final readonly class RankState
{
    public function __construct(
        /**
         * The map position this rank's key owns, or null for a key with no slot
         * of its own — a gap insertion (§8.5) or an append past the map
         * (§8.3.1). See `ExpectedTimeCalculator::slotPositionOf()`.
         */
        public ?int $slotPosition,
        public bool $isCompleted,
        public ?CarbonImmutable $endedAt,
        public bool $isInProgress,
    ) {}
}

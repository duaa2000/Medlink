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
        /**
         * Spec §12.2b — the literal clock time an explicit staff-directed
         * request (a directed slot claim or a gap insertion) asked for, or
         * null for an ordinary forward-search (route c) rank.
         *
         * When present, `cascadingStartTimes()` uses this directly as the
         * rank's `nominal_slot_time`, in place of `forRank()`'s flat-Δ
         * computation — no Δ term is ever added to it, regardless of timing.
         */
        public ?CarbonImmutable $requestedSlotTime = null,
    ) {}
}

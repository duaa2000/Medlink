<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12.2a (v7, proposed) — one appointment's contribution to the
 * cascading recurrence: everything `ExpectedTimeCalculator::cascadingStartTimes()`
 * needs to know about the appointment at one rank, and nothing more.
 *
 * **A rank is a place, not a row (v8, §12.2a).** Every row sharing one internal
 * key is the same rank: the live occupant supplies the state, and a place with
 * no live occupant is a hole that still holds one consultation duration until
 * someone takes it. `ExpectedTimeResolver` builds one of these per key.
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
        /**
         * Spec §12.2a (v8) — true when the place also holds a row *without* a
         * requested time (a route (c) occupant of a place whose earlier holder
         * was directed). The place's baseline is then the later of the literal
         * time and the flat slot time, so that taking over a hole can never
         * publish an earlier time than the hole itself did (§12.6).
         */
        public bool $flatBaselineAlsoApplies = false,
        /**
         * Scheduling Spec v11 §12.2a — true when a live patient who has not
         * finished holds this place (waiting, or in the room). A hole is false:
         * nobody is there, so nothing can be held back by the room being busy.
         * A hole only passes lateness on from the rank before it.
         */
        public bool $hasOpenOccupant = false,
    ) {}
}

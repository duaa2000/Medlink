<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Scheduling Spec v11 §12.2a — a consultation held by a patient who was
 * examined out of turn and so occupies no place in the queue.
 *
 * It still takes the room. `ExpectedTimeCalculator::roomBusyUntil()` turns
 * these into the moment before which no waiting appointment can start.
 *
 * A plain snapshot, like `RankState`, so the calculator stays pure and takes
 * only the primitives its arithmetic needs.
 */
final readonly class OutOfQueueConsultation
{
    public function __construct(
        public CarbonImmutable $startedAt,
        public ?CarbonImmutable $endedAt,
        /** Still in the room: the consultation runs on for as long as `now` does. */
        public bool $isInProgress,
    ) {}
}

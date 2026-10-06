<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * The times a staff booking can take in one session right now (Spec v12).
 *
 * A snapshot: it is read without the session lock and can be overtaken by
 * another booking or by the clock before it is used. The booking transaction
 * rechecks the chosen place under the lock (`PositionClaimService::claimChosenPlace`).
 */
final class AvailableSlots
{
    /**
     * @param  list<AvailableSlot>  $slots  In queue order. Never empty: staff may always
     *                                      add an extra appointment after the last one (§8.3.1).
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly CarbonImmutable $generatedAt,
        public readonly array $slots,
    ) {}

    /**
     * The earliest offered time — preselected by the screens so the common case
     * stays one click.
     */
    public function defaultSlotKey(): int
    {
        return $this->slots[0]->slotKey;
    }
}

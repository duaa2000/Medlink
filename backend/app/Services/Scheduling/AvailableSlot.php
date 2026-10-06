<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * One time a staff booking can take, as offered to the employee (Spec v12).
 *
 * Deliberately only a key and a time. The screen does not explain why a time is
 * on the list, so nothing that would explain it — a label, a reason, a queue
 * number — is carried: a value no client reads is a value to maintain.
 */
final class AvailableSlot
{
    public function __construct(
        /** The place's internal ordering key. Sent back as `slot_key`; opaque to clients. */
        public readonly int $slotKey,
        /** The Expected Time the appointment would be published at. An estimate, never a promise. */
        public readonly CarbonImmutable $time,
    ) {}
}

<?php

namespace App\Services\Booking;

use App\Models\ClinicStaff;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One booking to create, as the domain sees it.
 *
 * Carries the actor because almost every rule that differs between a patient
 * and an employee — the Daily gate, the capacity outcome, whether a time may be
 * requested — turns on it. Passing it as one value keeps those decisions
 * consistent instead of each collaborator inferring the actor for itself.
 */
final class BookingRequest
{
    public function __construct(
        public readonly int $sessionVisitId,
        public readonly Patient $patient,
        public readonly ?string $attendeeName,
        public readonly ?ClinicStaff $bookedByStaff = null,
        public readonly ?CarbonImmutable $requestedTime = null,
        public readonly bool $confirmOverCapacity = false,
        // Spec §8.4–§8.5: accepts a placement that differs from what staff
        // typed (extra appointment, spaced-out gap insertion, Advance past the
        // planned end). Never takes effect by itself when $confirmedPlacementTime
        // is given: it must equal the time the employee was shown.
        public readonly bool $confirmScheduleDrift = false,
        // Spec §7.7, §18.1: accepts a staff Advance booking past the quota.
        public readonly bool $confirmAdvanceQuota = false,
        // The `placement_time` the confirmation was shown for. When present, a
        // confirmation is honoured only if the placement recomputed under the
        // session lock still lands at that time (Spec §8.4a step 4).
        public readonly ?CarbonImmutable $confirmedPlacementTime = null,
        // Spec §11a.1: a postponed patient always receives a new queue number,
        // so the booking made for a different-day postponement must never be
        // placed on a place that carries none (a vacated insertion, §8.3.2).
        public readonly bool $mustReceiveQueueNumber = false,
        // Spec v12 §8.4, route (c′): the internal key of a place the employee
        // chose from the available-slots list, instead of a typed time.
        public readonly ?int $chosenSlotKey = null,
    ) {
        // A patient never names a place or a time, and a typed time and a chosen
        // place are two different ways of saying where — both is a mistake in
        // the caller, never something to resolve silently.
        if ($chosenSlotKey !== null && ($bookedByStaff === null || $requestedTime !== null)) {
            throw new InvalidArgumentException('A chosen slot is for a staff booking and excludes a requested time.');
        }
    }

    /**
     * Booking origin (Booking Policy §2) — who created it, never what channel it
     * lands in. The two are independent, and a staff booking is not
     * automatically Daily (invariant 3).
     */
    public function isStaffBooking(): bool
    {
        return $this->bookedByStaff !== null;
    }
}

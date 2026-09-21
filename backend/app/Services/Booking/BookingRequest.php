<?php

namespace App\Services\Booking;

use App\Models\ClinicStaff;
use App\Models\Patient;
use Carbon\CarbonImmutable;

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
        // Spec §8.4a (v7, proposed): accepts the alternative slot proposed for
        // a $requestedTime overtaken by schedule drift. Meaningless without a
        // $requestedTime, and ignored unless a prior request already returned
        // ScheduleDriftConfirmationRequiredException for this exact request.
        public readonly bool $confirmScheduleDrift = false,
    ) {}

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

<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §4.1 — one account, one booking per attendee per session.
 *
 * An account may legitimately hold several bookings in one session, for a
 * patient and their family members. What it may not do is book the same
 * attendee twice, which is a duplicate rather than a second person.
 */
final class DuplicateAttendeeException extends DomainRuleException
{
    public static function forAttendee(string $attendeeName): self
    {
        return new self(
            'يوجد حجز قائم بهذا الاسم في هذه الجلسة.',
            ['attendee_name' => $attendeeName],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::CONFLICT;
    }
}

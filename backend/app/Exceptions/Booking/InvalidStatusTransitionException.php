<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The appointment cannot move from its current status to the requested one.
 */
final class InvalidStatusTransitionException extends DomainRuleException
{
    public static function between(string $from, string $to): self
    {
        return new self(
            'لا يمكن تغيير حالة الموعد إلى الحالة المطلوبة.',
            ['current_status' => $from, 'requested_status' => $to],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::INVALID_STATUS_TRANSITION;
    }
}

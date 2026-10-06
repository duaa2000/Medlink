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

    /**
     * A patient examined out of turn has no place to wait in: it was released
     * (Scheduling Spec v11 §10) and may already belong to someone else. Sending
     * them back to the waiting list would leave an appointment with no number
     * and no position, so it is refused; they are added again as a new
     * appointment if they must wait.
     */
    public static function placeReleased(string $from, string $to): self
    {
        return new self(
            'لا يمكن إعادة مريض عُوين قبل دوره إلى الانتظار، فقد أُفرغ موضعه.',
            ['current_status' => $from, 'requested_status' => $to, 'reason' => 'place_released'],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::INVALID_STATUS_TRANSITION;
    }
}

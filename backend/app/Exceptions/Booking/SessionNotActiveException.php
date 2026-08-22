<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The session's operational status does not permit the requested action.
 *
 * Booking Policy §12: the planned end time is never the reason a session is
 * unavailable — only its explicit status is.
 */
final class SessionNotActiveException extends DomainRuleException
{
    public static function forStatus(string $currentStatus, string $attemptedAction): self
    {
        return new self(
            'لا يمكن تنفيذ هذا الإجراء على الجلسة الحالية.',
            ['current_status' => $currentStatus, 'attempted_action' => $attemptedAction],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::SESSION_NOT_ACTIVE;
    }
}

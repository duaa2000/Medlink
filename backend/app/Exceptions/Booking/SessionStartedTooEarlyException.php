<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §7.6 — a session cannot be started before its planned start.
 *
 * The rule is absolute. If a doctor genuinely begins earlier, the planned start
 * is wrong and belongs in the schedule template; it is not worked around here.
 *
 * Rendered as 422 rather than 409: the request named a moment the rule does not
 * allow, and it becomes valid simply by waiting, so it is a bad request rather
 * than a conflict with some other state.
 */
final class SessionStartedTooEarlyException extends DomainRuleException
{
    public static function before(string $plannedStartAt): self
    {
        return new self(
            'لا يمكن بدء الجلسة قبل وقت البدء المخطط.',
            ['planned_start_at' => $plannedStartAt],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::VALIDATION_FAILED;
    }
}

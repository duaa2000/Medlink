<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §8.4 corollary, extended to a same-day postponement's
 * explicit time: `target_time` (single mode) or the shifted time a group
 * move computes from `shift_minutes` has already elapsed relative to the
 * current moment.
 *
 * Refused outright rather than silently redirected to the nearest available
 * position — same reasoning as PostponeWouldMoveEarlierException: the
 * employee sees a confirmation for one outcome and must get exactly that
 * outcome, never a substituted one.
 */
final class PostponeTimeInPastException extends DomainRuleException
{
    public static function forVisit(int $visitId, string $requestedAt, string $now): self
    {
        return new self(
            'الوقت المطلوب للتأجيل قد انقضى بالفعل.',
            [
                'visit_id' => $visitId,
                'requested_time' => $requestedAt,
                'now' => $now,
            ],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::POSTPONE_TIME_IN_PAST;
    }
}

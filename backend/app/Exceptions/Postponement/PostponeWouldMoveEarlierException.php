<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §11a.3 rejection 1 — the postponement would place an
 * appointment earlier than the Expected Time its patient has already been
 * shown.
 *
 * Refused outright rather than clamped to the published time. Silently
 * adjusting the request would mean the employee sees a confirmation for one
 * outcome and gets another, and §11a.3 is explicit that none of its three
 * rejections may be "silently adjusted, partially applied, or forced through".
 *
 * This is §12.6 applied at the point of request instead of being discovered
 * afterwards, when the patient has already been told.
 */
final class PostponeWouldMoveEarlierException extends DomainRuleException
{
    public static function forVisit(int $visitId, string $publishedAt, string $proposedAt): self
    {
        return new self(
            'لا يمكن تقديم موعد المريض إلى وقت أبكر من الوقت المعلن له.',
            [
                'visit_id' => $visitId,
                'published_expected_time' => $publishedAt,
                'proposed_expected_time' => $proposedAt,
            ],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::POSTPONE_WOULD_MOVE_EARLIER;
    }
}

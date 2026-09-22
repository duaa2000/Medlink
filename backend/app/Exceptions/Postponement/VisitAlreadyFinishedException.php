<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §11a.3 rejection 3 — the appointment has reached a final
 * outcome, so there is nothing left to move.
 *
 * §11a.3 names `completed` and `no_show`. `cancelled` is refused here too: it
 * is the third terminal state and equally has nothing to postpone. That is not
 * an extension of the rule but the same rule — the specification names the two
 * cases a group range could plausibly select, and a cancelled appointment is
 * never selected by one because it has no Expected Time to fall inside the
 * range. Only a single postponement naming its id can reach it.
 */
final class VisitAlreadyFinishedException extends DomainRuleException
{
    public static function forVisit(int $visitId, string $status): self
    {
        return new self(
            'لا يمكن تأجيل موعد منتهٍ.',
            ['visit_id' => $visitId, 'status' => $status],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::VISIT_ALREADY_FINISHED;
    }
}

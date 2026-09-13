<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Services\Sessions\PostponementService;

/**
 * Scheduling Spec §11a.4 — a postponement described but not yet accepted.
 *
 * Not a refusal, and modelled on OverCapacityConfirmationRequiredException for
 * exactly that reason: the same request with `confirm` succeeds. What makes it
 * an *exception* rather than a return value is what that buys — thrown from
 * inside the service's transaction, it rolls the whole thing back, so the
 * preview it carries is the real outcome of really doing the work rather than a
 * second, parallel estimate of it. A separate dry-run code path would be the
 * usual way to get a preview, and it would be the wrong way: it could drift
 * from the code that applies the change, and then the employee would be
 * confirming something other than what happens.
 *
 * @see PostponementService::postpone()
 */
final class PostponementConfirmationRequiredException extends DomainRuleException
{
    /**
     * @param  array<string, mixed>  $preview  The outcome, computed and rolled back.
     */
    public static function forPreview(array $preview): self
    {
        return new self(
            'يرجى تأكيد تأجيل هذه المواعيد.',
            ['postponement' => $preview],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::POSTPONE_CONFIRMATION_REQUIRED;
    }
}

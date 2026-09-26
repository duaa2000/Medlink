<?php

namespace App\Exceptions\Visits;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * A phone/name correction is scoped to visits staff might still act on.
 *
 * Blocked outright once the visit itself has reached a final outcome
 * (`completed`, `no_show`, `cancelled`) or is actively being examined right
 * now (`in_progress`) — a correction has nothing left to serve either way —
 * and blocked regardless of the visit's own status once the session it
 * belongs to has already closed out (`completed`, `cancelled`).
 *
 * Deliberately its own exception rather than a reuse of
 * VisitAlreadyFinishedException (postponement's rejection for a finished
 * visit) or SessionNotActiveException's generic wording: neither speaks of
 * correcting an identity, and the postponement one never blocks
 * `in_progress`, which this feature must.
 */
final class IdentityCorrectionNotAllowedException extends DomainRuleException
{
    public static function forVisitStatus(int $visitId, string $status): self
    {
        return new self(
            'لا يمكن تعديل بيانات موعد منتهٍ أو قيد الكشف حالياً.',
            ['visit_id' => $visitId, 'status' => $status],
        );
    }

    public static function forSessionStatus(int $visitId, string $sessionStatus): self
    {
        return new self(
            'لا يمكن تعديل بيانات موعد ضمن جلسة منتهية.',
            ['visit_id' => $visitId, 'session_status' => $sessionStatus],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::IDENTITY_CORRECTION_NOT_ALLOWED;
    }
}

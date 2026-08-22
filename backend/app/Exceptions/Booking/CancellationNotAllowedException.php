<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The appointment cannot be cancelled in its current state.
 *
 * Booking Policy §13/§14 govern what a cancellation *frees*; this exception only
 * covers whether cancelling is permitted at all.
 */
final class CancellationNotAllowedException extends DomainRuleException
{
    public static function forStatus(string $currentStatus): self
    {
        return new self(
            'لا يمكن إلغاء هذا الموعد في حالته الحالية.',
            ['current_status' => $currentStatus],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::CANCELLATION_NOT_ALLOWED;
    }
}

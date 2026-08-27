<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §17 — the same `Idempotency-Key` replayed with a different
 * payload.
 *
 * Refused rather than served, because the two readings are both dangerous: if
 * the client meant to retry, honouring the new payload would silently apply
 * something it did not send the first time; if it meant a new request, serving
 * the old result would silently discard it. The original is left untouched.
 */
final class IdempotencyKeyConflictException extends DomainRuleException
{
    public static function forKey(string $key): self
    {
        return new self(
            'تم استخدام مفتاح الطلب هذا مع بيانات مختلفة.',
            ['idempotency_key' => $key],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::CONFLICT;
    }
}

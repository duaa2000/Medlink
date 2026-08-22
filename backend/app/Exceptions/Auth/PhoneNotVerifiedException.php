<?php

namespace App\Exceptions\Auth;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The authenticated patient has no verified phone number.
 *
 * Distinct from a plain 403 so the client can route the user back into the OTP
 * flow rather than showing a generic "not allowed" message.
 */
final class PhoneNotVerifiedException extends DomainRuleException
{
    public static function make(): self
    {
        return new self('يجب تأكيد رقم الهاتف قبل متابعة هذه العملية.');
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::PHONE_NOT_VERIFIED;
    }
}

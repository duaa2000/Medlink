<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Enforces the Syrian mobile format used as the identity for patients, clinic
 * staff, and doctors: exactly "09" followed by 8 digits, no other characters.
 */
class SyrianMobileNumber implements ValidationRule
{
    public const PATTERN = '/^09[0-9]{8}$/';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match(self::PATTERN, $value)) {
            $fail('رقم الهاتف غير صحيح، يجب أن يكون رقم سوري فعال.');
        }
    }
}

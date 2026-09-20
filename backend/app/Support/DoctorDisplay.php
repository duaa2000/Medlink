<?php

namespace App\Support;

/**
 * Presentation-only "د." title prefix for doctor names shown in the patient
 * Blade UI. The database and API never store this prefix — it is added here,
 * once, so every view applies the same rule instead of hardcoding it.
 */
final class DoctorDisplay
{
    private const PREFIX_PATTERN = '/^(د\.|دكتور|طبيب|dr\.?|prof\.?)\s*/iu';

    public static function name(?string $fullName): ?string
    {
        if ($fullName === null || trim($fullName) === '') {
            return $fullName;
        }

        $trimmed = trim($fullName);

        if (preg_match(self::PREFIX_PATTERN, $trimmed) === 1) {
            return $trimmed;
        }

        return 'د. '.$trimmed;
    }
}

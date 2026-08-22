<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The patient's record at this clinic is banned (clinic_patient.status = 'banned').
 *
 * The ban is per-clinic, never global: the same patient may be active elsewhere.
 */
final class PatientBannedException extends DomainRuleException
{
    public static function atClinic(int $clinicId): self
    {
        return new self(
            'لا يمكن إجراء الحجز لهذا المريض في هذه العيادة.',
            ['clinic_id' => $clinicId],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::PATIENT_BANNED;
    }
}

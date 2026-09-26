<?php

namespace App\Exceptions\Visits;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Models\Patient;

/**
 * A staff-submitted phone correction matches an existing, different active
 * patient with prior history in the system.
 *
 * Not a refusal: patient-history merge is out of scope, but relinking this one
 * visit's identity is a legitimate correction. The response carries the
 * matched patient's identity so staff can render the confirmation prompt
 * ("this number belongs to an existing patient — link this appointment to
 * them?"); the same request repeated with `confirm_relink` performs the
 * relink. Same shape as OverCapacityConfirmationRequiredException and
 * PostponementConfirmationRequiredException — never relinked silently on the
 * first submit.
 */
final class IdentityRelinkConfirmationRequiredException extends DomainRuleException
{
    public static function for(Patient $existingPatient): self
    {
        return new self(
            'يوجد مريض آخر مسجل بهذا الرقم ولديه سجل سابق. هل تريد ربط هذا الموعد بحسابه؟',
            [
                'existing_patient' => [
                    'id' => $existingPatient->id,
                    'name' => $existingPatient->full_name,
                    'phone' => $existingPatient->phone,
                ],
            ],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::IDENTITY_RELINK_CONFIRMATION_REQUIRED;
    }
}

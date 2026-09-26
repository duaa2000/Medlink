<?php

namespace App\Exceptions\Visits;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Models\Patient;

/**
 * The patient a phone correction would relink to already holds another active
 * visit in this same session.
 *
 * Rejected outright rather than allowed: relinking anyway would leave two
 * visits in one session pointing at the same patient identity, which this
 * feature does not attempt to reconcile (patient-history merge is explicitly
 * out of scope). Staff must resolve the conflict manually — e.g. cancel one of
 * the two appointments — before retrying the correction.
 */
final class IdentityRelinkTargetAlreadyBookedException extends DomainRuleException
{
    public static function for(Patient $existingPatient): self
    {
        return new self(
            'هذا المريض لديه بالفعل موعد فعّال في هذه الجلسة، ولا يمكن ربط موعد آخر بحسابه.',
            ['existing_patient_id' => $existingPatient->id],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::IDENTITY_RELINK_TARGET_ALREADY_BOOKED;
    }
}

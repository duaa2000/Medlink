<?php

namespace App\Exceptions\Visits;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Models\Visit;

/**
 * Exactly one visit per session may be `in_progress` at a time. Raised when
 * "Examine now" targets a visit while another one is already the session's
 * current patient.
 *
 * Not a refusal: staff may confirm the replacement (which completes the
 * current patient's consultation and starts the target's), so the response
 * carries both patients' identity rather than a dead end — the same shape as
 * OverCapacityConfirmationRequiredException and
 * PostponementConfirmationRequiredException.
 */
final class CurrentPatientExistsException extends DomainRuleException
{
    public static function between(Visit $current, Visit $target): self
    {
        return new self(
            'يوجد مريض قيد الفحص حاليًا. تأكيد هذا الإجراء سينهي استشارته ويبدأ استشارة المريض الجديد.',
            [
                'current_patient' => [
                    'visit_id' => $current->id,
                    'name' => self::displayName($current),
                ],
                'target_patient' => [
                    'visit_id' => $target->id,
                    'name' => self::displayName($target),
                ],
            ],
        );
    }

    private static function displayName(Visit $visit): ?string
    {
        return $visit->attendee_name ?? $visit->clinicPatient?->patient?->full_name;
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::CURRENT_PATIENT_EXISTS;
    }
}

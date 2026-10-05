<?php

namespace App\Exceptions\Visits;

use App\Enums\ApiErrorCode;
use App\Enums\SessionActivation;
use App\Exceptions\DomainRuleException;
use App\Models\Visit;

/**
 * "Examine now" was asked for in a session that is not running — it has not
 * been started, or its intake is paused.
 *
 * Not a refusal: confirming starts (or resumes) the session and then examines
 * the patient, in one transaction. So the response says which of the two will
 * happen and names the patients involved, in the same shape as
 * CurrentPatientExistsException, and the same request with
 * `confirm_session_activation` goes through.
 *
 * A paused session keeps its current patient, so that patient is named too:
 * one dialog then covers everything confirming will do.
 */
final class SessionActivationRequiredException extends DomainRuleException
{
    public static function for(
        SessionActivation $activation,
        Visit $target,
        ?Visit $current,
        string $plannedStartAt,
    ): self {
        $message = match ($activation) {
            SessionActivation::Start => 'لم تبدأ الجلسة بعد. تأكيد هذا الإجراء سيبدأ الجلسة ثم يبدأ معاينة المريض.',
            SessionActivation::Resume => 'الاستقبال متوقف مؤقتاً. تأكيد هذا الإجراء سيستأنف الجلسة ثم يبدأ معاينة المريض.',
        };

        return new self($message, [
            'required_action' => $activation->value,
            'planned_start_at' => $plannedStartAt,
            'target_patient' => [
                'visit_id' => $target->id,
                'name' => $target->displayName(),
            ],
            'current_patient' => $current === null ? null : [
                'visit_id' => $current->id,
                'name' => $current->displayName(),
            ],
        ]);
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::SESSION_ACTIVATION_REQUIRED;
    }
}

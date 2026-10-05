<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class ExamineNowRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $visit = $this->route('visit');

        if (! ($user?->can('examineNow', $visit) ?? false)) {
            return false;
        }

        if (! $this->boolean('confirm_session_activation')) {
            return true;
        }

        // Confirming activation starts or resumes the session, which is a
        // session-level act with its own abilities. Today they are the same
        // clinic-scope check as examining, but authorization is stated where
        // the act happens rather than inherited from a coincidence, so a
        // future divergence cannot turn this flag into a way around it. Which
        // of the two applies is decided under the session lock, so both are
        // required.
        $session = $visit->sessionVisit;

        return $user->can('start', $session) && $user->can('resume', $session);
    }

    public function rules(): array
    {
        return [
            // Absent or false: if another visit is already the session's
            // current patient, the request is refused with
            // CURRENT_PATIENT_EXISTS instead of silently completing it.
            // true only after staff have seen who that patient is and
            // confirmed replacing them.
            'confirm_end_current' => ['sometimes', 'boolean'],

            // Absent or false: if the session has not started or is paused,
            // the request is refused with SESSION_ACTIVATION_REQUIRED instead
            // of starting or resuming it on the caller's behalf. true only
            // after staff have seen which of the two will happen.
            'confirm_session_activation' => ['sometimes', 'boolean'],
        ];
    }
}

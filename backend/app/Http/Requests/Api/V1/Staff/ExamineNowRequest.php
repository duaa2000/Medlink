<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class ExamineNowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('examineNow', $this->route('visit')) ?? false;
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
        ];
    }
}

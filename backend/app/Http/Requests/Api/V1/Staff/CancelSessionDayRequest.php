<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class CancelSessionDayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('cancelDay', $this->route('sessionVisit')) ?? false;
    }

    public function rules(): array
    {
        return [
            // Only cancel_day is accepted. postpone_selected and postpone_day
            // move patients to another date, which needs the delay-propagation
            // rules (Scheduling Spec §12) and the internal ordering key (§8.2,
            // still UNRESOLVED). Sending either is a validation error, not a
            // silently ignored value.
            'action' => ['required', 'in:cancel_day'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}

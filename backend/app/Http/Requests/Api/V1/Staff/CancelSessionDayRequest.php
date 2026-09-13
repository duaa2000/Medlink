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
            // Only cancel_day is accepted. Postponement is a different
            // operation with its own endpoint (STAFF_API_DOCS.md §7.7):
            // cancelling the day moves nobody. Sending postpone_selected or
            // postpone_day here is a validation error, not a silently
            // ignored value.
            'action' => ['required', 'in:cancel_day'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}

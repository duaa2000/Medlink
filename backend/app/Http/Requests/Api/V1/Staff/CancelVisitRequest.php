<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class CancelVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('cancel', $this->route('visit')) ?? false;
    }

    public function rules(): array
    {
        return [
            // Required here, unlike a patient cancellation, so a clinic-initiated
            // cancellation is always attributable.
            'cancellation_reason' => ['required', 'string', 'max:255'],
        ];
    }
}

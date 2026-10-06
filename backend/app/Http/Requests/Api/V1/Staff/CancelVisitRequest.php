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
            // Optional, exactly as for a patient cancellation. A blank value
            // reaches the service as null (ConvertEmptyStringsToNull).
            'cancellation_reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}

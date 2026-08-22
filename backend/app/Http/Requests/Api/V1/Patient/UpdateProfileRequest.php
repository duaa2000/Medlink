<?php

namespace App\Http\Requests\Api\V1\Patient;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route's guard already established that this is a verified patient
        // acting on their own record; there is no other record to reach.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'min:3', 'max:255'],
            'date_of_birth' => ['nullable', 'date', 'after:1900-01-01', 'before:today'],
            'gender' => ['nullable', 'in:male,female'],
            'governorate_id' => [
                'nullable',
                'integer',
                Rule::exists('governorates', 'id')->where('is_active', true),
            ],
            // Rejected loudly rather than silently dropped: changing a phone
            // number must go through OTP verification.
            'phone' => ['prohibited'],
        ];
    }
}

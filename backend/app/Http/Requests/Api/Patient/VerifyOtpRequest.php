<?php

namespace App\Http\Requests\Api\Patient;

use App\Rules\SyrianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

class VerifyOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Independent boundary check (defense in depth): never assume the
            // phone is well-formed just because RequestOtpRequest validated it.
            'phone' => ['required', 'string', new SyrianMobileNumber()],
            'code' => ['required', 'string', 'size:6'],
        ];
    }
}
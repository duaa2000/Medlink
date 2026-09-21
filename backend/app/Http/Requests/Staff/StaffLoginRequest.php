<?php

namespace App\Http\Requests\Staff;

use App\Rules\SyrianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared by both the API (mobile) and Web (session) clinic-staff login
 * controllers — the credential shape is identical for both channels.
 */
class StaffLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', new SyrianMobileNumber()],
            'password' => ['required', 'string'],
        ];
    }
}

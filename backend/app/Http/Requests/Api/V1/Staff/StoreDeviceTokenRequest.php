<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Enums\DevicePlatform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceTokenRequest extends FormRequest
{
    /**
     * As with the patient counterpart, the owner is the authenticated staff
     * member from the guard and never a request field — so there is nothing to
     * authorize beyond being authenticated. In particular the caller cannot
     * name a clinic, so a token can never be attached to another clinic's
     * staff.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', Rule::enum(DevicePlatform::class)],
        ];
    }
}

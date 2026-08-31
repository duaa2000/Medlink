<?php

namespace App\Http\Requests\Api\V1\Patient;

use App\Enums\DevicePlatform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDeviceTokenRequest extends FormRequest
{
    /**
     * No resource-level check: the token is registered to the authenticated
     * patient, taken from the guard. There is no id in the request that could
     * point at anybody else, which is the property that makes cross-tenant
     * registration impossible rather than merely denied.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // 512 matches the column. FCM does not contractually bound token
            // length at 255, and a token truncated by validation would be
            // stored looking valid and fail silently at send time.
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', Rule::enum(DevicePlatform::class)],
        ];
    }
}

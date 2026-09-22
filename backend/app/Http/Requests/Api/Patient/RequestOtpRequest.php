<?php

namespace App\Http\Requests\Api\Patient;

use App\Models\Patient;
use App\Rules\SyrianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RequestOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', new SyrianMobileNumber()],
            'full_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * full_name إلزامي فقط لو الرقم جديد أو لسه غير مُتحقق منه.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $phone = $this->input('phone');

            if (! $phone) {
                return;
            }

            $isNewOrUnverified = ! Patient::verified()->where('phone', $phone)->exists();

            if ($isNewOrUnverified && ! $this->filled('full_name')) {
                $validator->errors()->add('full_name', 'الاسم مطلوب عند التسجيل لأول مرة.');
            }
        });
    }
}
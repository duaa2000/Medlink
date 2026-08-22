<?php

namespace App\Http\Requests\Api\V1\Public;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ListDoctorsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'specialization_id' => ['nullable', 'integer', 'exists:specializations,id'],
            'governorate_id' => ['nullable', 'integer', 'exists:governorates,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            // Allowlist. A real column name is rejected here, which is what keeps
            // the sort out of reach of the query builder.
            'sort' => ['nullable', 'in:name,nearest'],
            'page' => ['nullable', 'integer', 'min:1'],
            // Capped at 25, not 50: each result embeds the doctor's clinics and
            // their working hours, so a large page becomes a very large payload
            // on a mobile connection. Default is 10 (see DoctorDirectoryService).
            'per_page' => ['nullable', 'integer', 'between:1,25'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('sort') !== 'nearest') {
                return;
            }

            if ($this->input('latitude') === null || $this->input('longitude') === null) {
                $validator->errors()->add('sort', 'Sorting by nearest requires latitude and longitude.');
            }
        });
    }
}

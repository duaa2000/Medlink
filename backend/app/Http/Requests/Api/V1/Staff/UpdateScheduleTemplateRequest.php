<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class UpdateScheduleTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('scheduleTemplate')) ?? false;
    }

    public function rules(): array
    {
        return [
            'day_of_week' => ['sometimes', 'in:sunday,monday,tuesday,wednesday,thursday,friday,saturday'],
            'start_time' => ['sometimes', 'date_format:H:i'],
            'end_time' => ['sometimes', 'date_format:H:i', 'after:start_time'],
            // 'sometimes' still allows a partial update that omits the field, but it
            // can no longer be cleared to null - capacity is mandatory.
            'max_patients' => ['sometimes', 'integer', 'between:1,1000'],
            'advance_booking_quota' => ['sometimes', 'nullable', 'integer', 'min:0', 'lte:max_patients'],
            'clinic_id' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Models\ScheduleTemplate;
use Illuminate\Foundation\Http\FormRequest;

class StoreScheduleTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $clinic = $this->user()?->clinic;

        return $clinic !== null && $this->user()->can('create', [ScheduleTemplate::class, $clinic]);
    }

    public function rules(): array
    {
        return [
            'day_of_week' => ['required', 'in:sunday,monday,tuesday,wednesday,thursday,friday,saturday'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'max_patients' => ['nullable', 'integer', 'between:1,1000'],

            // Booking Policy §6 and Scheduling Spec §2: a ceiling on Advance
            // bookings, never a reserved block, and never above total capacity.
            'advance_booking_quota' => ['nullable', 'integer', 'min:0', 'lte:max_patients'],

            // Derived from the token, never accepted from the client.
            'clinic_id' => ['prohibited'],
        ];
    }
}

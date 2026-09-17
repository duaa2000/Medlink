<?php

namespace App\Http\Requests\Api\V1\Staff;

use Illuminate\Foundation\Http\FormRequest;

class UpdateClinicSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('clinic')) ?? false;
    }

    public function rules(): array
    {
        return [
            'address_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9]{8,15}$/'],
            'show_phone_to_patients' => ['sometimes', 'boolean'],
            'timezone' => ['sometimes', 'nullable', 'timezone'],
            'examination_fee' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'patient_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'standard_appointment_duration_minutes' => ['sometimes', 'integer', 'between:5,120'],

            // Booking Policy §7 caps the advance search at 180 calendar days, so
            // a longer window could never be satisfied.
            'advance_booking_window_days' => ['sometimes', 'integer', 'between:1,180'],

            'daily_booking_enabled' => ['sometimes', 'boolean'],

            // Scheduling Spec §7.1 lets the clinic open the daily window one day
            // before the session or on the same day, so the offset may exceed a
            // full day. 2880 covers any time on the previous calendar day.
            'daily_booking_opens_minutes_before' => ['sometimes', 'nullable', 'integer', 'between:0,2880'],

            // The same choice stated as a fixed clock time, identical on every
            // working day whatever time that day's session starts — which the
            // offset above cannot express. Setting it makes it the authority;
            // clearing it returns the clinic to the offset
            // (Services\Availability\DailyBookingWindow::opensAt).
            'daily_booking_opens_at' => ['sometimes', 'nullable', 'date_format:H:i'],

            // §7.1 describes exactly two cases — that morning, or the evening
            // before — so this is not a free day count.
            'daily_booking_opens_days_before' => ['sometimes', 'integer', 'in:0,1'],

            // Both offsets count backwards from the session start, so closing
            // must not sit further back than opening.
            'daily_booking_closes_minutes_before' => [
                'sometimes', 'nullable', 'integer', 'between:0,2880',
                'lte:daily_booking_opens_minutes_before',
            ],

            'allow_patient_time_selection' => ['sometimes', 'boolean'],

            // Administrative. `status` is the subscription state: staff must not
            // be able to reactivate their own clinic.
            'doctor_id' => ['prohibited'],
            'governorate_id' => ['prohibited'],
            'status' => ['prohibited'],
            'clinic_id' => ['prohibited'],
        ];
    }
}

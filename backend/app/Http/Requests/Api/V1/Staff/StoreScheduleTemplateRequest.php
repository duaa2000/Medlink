<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Models\ScheduleTemplate;
use Illuminate\Foundation\Http\FormRequest;

class StoreScheduleTemplateRequest extends FormRequest
{
    /** Mirrors the column default so all three layers agree on one number. */
    public const DEFAULT_MAX_PATIENTS = 60;

    public function authorize(): bool
    {
        $clinic = $this->user()?->clinic;

        return $clinic !== null && $this->user()->can('create', [ScheduleTemplate::class, $clinic]);
    }

    /**
     * Total Appointment Capacity is mandatory, but an omitted value is a
     * reasonable client shorthand rather than an error, so it takes the default
     * instead of being rejected. An explicit null is still a validation
     * failure: clearing capacity is exactly the state that has no placement map
     * (Scheduling Spec 6.3.2), and silently rewriting it would hide the intent.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('max_patients')) {
            $this->merge(['max_patients' => self::DEFAULT_MAX_PATIENTS]);
        }
    }

    public function rules(): array
    {
        return [
            'day_of_week' => ['required', 'in:sunday,monday,tuesday,wednesday,thursday,friday,saturday'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            // Required: a template with no capacity would produce a session with no
            // placement map (Scheduling Spec 6.3.2). prepareForValidation()
            // supplies the default when the client omits it entirely.
            'max_patients' => ['required', 'integer', 'between:1,1000'],

            // Booking Policy §6 and Scheduling Spec §2: a ceiling on Advance
            // bookings, never a reserved block, and never above total capacity.
            'advance_booking_quota' => ['nullable', 'integer', 'min:0', 'lte:max_patients'],

            // Derived from the token, never accepted from the client.
            'clinic_id' => ['prohibited'],
        ];
    }
}

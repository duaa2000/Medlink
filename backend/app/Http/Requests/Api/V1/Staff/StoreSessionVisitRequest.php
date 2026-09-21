<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Models\SessionVisit;
use App\Models\Visit;
use App\Rules\SyrianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Scheduling Spec §9 — a clinic employee adds a patient.
 *
 * The session comes from the route, so it is not accepted in the body: a
 * mismatch between the two would be ambiguous, and the route is what the
 * policy authorized against.
 */
class StoreSessionVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $session = $this->route('sessionVisit');

        if (! $session instanceof SessionVisit) {
            return false;
        }

        return $this->user()?->can('create', [Visit::class, $session->clinic]) ?? false;
    }

    public function rules(): array
    {
        return [
            // Booking Policy §24: the phone is the identity. A known one reuses
            // the existing patient; an unknown one creates a record.
            'phone' => ['required', 'string', new SyrianMobileNumber()],

            // The name goes on the booking, never onto the patient's account
            // (§24) — a clinic cannot rename someone by booking for them.
            'attendee_name' => ['required', 'string', 'max:255'],

            // §8.3 route (b)/(a): a chosen time lands on a free position, or
            // becomes a gap insertion when it falls between two claimed ones.
            'requested_time' => ['nullable', 'date_format:H:i'],

            // §18.4: capacity is a warning for staff, not a refusal, and the
            // booking proceeds only once this is explicitly true.
            'confirm_over_capacity' => ['sometimes', 'boolean'],

            // §8.4a (v7, proposed): accepts the alternative slot proposed when
            // requested_time has been overtaken by schedule drift.
            'confirm_schedule_drift' => ['sometimes', 'boolean'],

            'clinic_id' => ['prohibited'],
            'session_visit_id' => ['prohibited'],
            'queue_number' => ['prohibited'],
            'booking_channel' => ['prohibited'],
            'is_over_capacity' => ['prohibited'],
        ];
    }
}

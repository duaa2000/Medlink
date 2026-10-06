<?php

namespace App\Http\Requests\Api\V1\Patient;

use App\Models\Visit;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Scheduling Spec §7.7 — a patient books one specific eligible session.
 *
 * The session is named explicitly and never inferred: the channel follows from
 * which session was chosen together with when the request arrives, so letting
 * the server pick "the next one" would decide the channel on the patient's
 * behalf.
 */
class StoreVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Visit::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'session_visit_id' => ['required', 'integer', 'exists:session_visits,id'],

            // Spec §4.1: an account may hold several bookings in one session for
            // different attendees. Omitted means the account holder themselves.
            'attendee_name' => ['nullable', 'string', 'max:255'],

            // Patients have no capacity override (§18.4) and cannot request a
            // specific time — both are staff-only, so accepting either here
            // would invite a client to try.
            'confirm_over_capacity' => ['prohibited'],
            'requested_time' => ['prohibited'],
            // Nor can a patient name a place from the staff list (Spec v12).
            'slot_key' => ['prohibited'],
            'queue_number' => ['prohibited'],
            'booking_channel' => ['prohibited'],
        ];
    }
}

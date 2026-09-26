<?php

namespace App\Http\Requests\Api\V1\Staff;

use App\Rules\SyrianMobileNumber;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff correcting a mistyped phone (and optionally the attendee name) on one
 * visit, from the appointments/queue screen. Scoped to a single visit — this
 * is not a general "edit patient" endpoint.
 */
class CorrectVisitIdentityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('correctIdentity', $this->route('visit')) ?? false;
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', new SyrianMobileNumber],

            // The name corrected here belongs to the booking
            // (`visits.attendee_name`), never to the patient's account —
            // same rule as StoreSessionVisitRequest.
            'attendee_name' => ['nullable', 'string', 'max:255'],

            // The corrected phone may match a different, existing active
            // patient with prior history. That is never relinked on the
            // first submit — the client must resend with this flag once the
            // staff member has confirmed the match shown to them.
            'confirm_relink' => ['sometimes', 'boolean'],

            'clinic_id' => ['prohibited'],
            'clinic_patient_id' => ['prohibited'],
            'queue_number' => ['prohibited'],
            'sort_key' => ['prohibited'],
            'is_over_capacity' => ['prohibited'],
        ];
    }
}

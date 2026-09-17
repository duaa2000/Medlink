<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Clinic;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The full clinic booking configuration — staff only.
 *
 * This is the one place every field the public profile withholds is exposed.
 *
 * @mixin Clinic
 */
class StaffClinicSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'clinic_id' => $this->id,
            'doctor' => $this->relationLoaded('doctor') && $this->doctor ? [
                'id' => $this->doctor->id,
                'full_name' => $this->doctor->full_name,
            ] : null,
            'governorate' => $this->relationLoaded('governorate') && $this->governorate
                ? new GovernorateResource($this->governorate)
                : null,
            'address_text' => $this->address_text,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'contact_phone' => $this->contact_phone,
            'show_phone_to_patients' => $this->show_phone_to_patients,
            'timezone' => $this->timezone,
            'examination_fee' => $this->examination_fee,
            'patient_notes' => $this->patient_notes,
            'standard_appointment_duration_minutes' => $this->standard_appointment_duration_minutes,
            'advance_booking_window_days' => $this->advance_booking_window_days,
            'daily_booking_enabled' => $this->daily_booking_enabled,
            'daily_booking_opens_minutes_before' => $this->daily_booking_opens_minutes_before,
            // The clock-time shape of the same setting. When `opens_at` is set
            // it is the authority and the offset above is inert; when it is
            // null the offset governs. Trimmed to "HH:MM" because that is what
            // the update endpoint accepts, and a round-trip must not need the
            // client to reshape it.
            'daily_booking_opens_at' => $this->daily_booking_opens_at
                ? substr((string) $this->daily_booking_opens_at, 0, 5)
                : null,
            'daily_booking_opens_days_before' => (int) $this->daily_booking_opens_days_before,
            'daily_booking_closes_minutes_before' => $this->daily_booking_closes_minutes_before,
            'allow_patient_time_selection' => $this->allow_patient_time_selection,
            // Subscription state. Read-only here: it is admin-managed, and staff
            // must not be able to reactivate their own clinic.
            'status' => $this->status,
        ];
    }
}

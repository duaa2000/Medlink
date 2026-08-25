<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An appointment as shown to clinic staff, in the session queue.
 *
 * `internal_queue_number` exposes the stored `visits.queue_number`. Scheduling
 * Spec §8.1 separates the patient-facing number from an internal ordering key
 * that is the real sort authority. That key now has a column — `visits.sort_key`
 * — but nothing writes it yet, so the stored integer remains the only populated
 * ordering signal and still serves both roles here. The name is kept to make
 * clear it is not the patient-facing number. Once `sort_key` is populated at
 * booking creation, this field must order by it instead.
 *
 * `expected_time` is null for the reason given in VisitResource.
 *
 * `booked_by_staff` is the booking *origin*; null means the patient booked
 * themselves. Origin and `booking_channel` are independent (Spec §3 rule 3) and
 * neither may be inferred from the other.
 *
 * @mixin Visit
 */
class StaffVisitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'internal_queue_number' => $this->queue_number,
            'queue_number' => null,
            'expected_time' => null,
            'status' => $this->status,
            'patient' => $this->relationLoaded('clinicPatient') && $this->clinicPatient?->relationLoaded('patient')
                ? new PatientSummaryResource($this->clinicPatient->patient)
                : null,
            'attendee_name' => $this->attendee_name,
            'booking_channel' => $this->booking_channel,
            'is_over_capacity' => $this->is_over_capacity,
            'booked_by_staff' => $this->relationLoaded('bookedByStaff') && $this->bookedByStaff ? [
                'id' => $this->bookedByStaff->id,
                'full_name' => $this->bookedByStaff->full_name,
            ] : null,
            'booked_at' => $this->booked_at?->toIso8601String(),
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'called_at' => $this->called_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
        ];
    }
}

<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An appointment as shown to clinic staff, in the session queue.
 *
 * Two distinct values, and only one of them orders the queue (STAFF_API_DOCS
 * §8.1 rule 4):
 *
 *  - `internal_queue_number` is the **internal ordering key**, `visits.sort_key`
 *    (Scheduling Spec §8.2) — the sort authority, and the only thing that
 *    determines order. Keys run in steps of 1000 with insertions between them,
 *    so the values are sparse by design: they are an ordering, not a count.
 *  - `queue_number` is the stable patient-facing integer — an identity, never a
 *    sort field (§12.7 rule 7). Null only for a staff insertion between two
 *    already-numbered appointments (§8.5).
 *
 * `expected_time` is derived on read (§12), never stored, and never a sort
 * field either.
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
            // Null for a patient examined out of turn (Scheduling Spec v11
            // §10): they released their place, so they have no position in the
            // queue — and the row still carries that place's key as its memory,
            // which the next booking may now share. Reporting it would show two
            // appointments at one position.
            'internal_queue_number' => $this->sort_key === null || $this->place_released_at !== null
                ? null
                : (int) $this->sort_key,
            'queue_number' => $this->queue_number,
            'expected_time' => app(ExpectedTimeResolver::class)->forVisit($this->resource)?->toIso8601String(),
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
            // Display-only fallback for the staff table's time column on a
            // cancelled/no_show row: neither transition has a dedicated
            // domain timestamp (VisitStatusService::timestampsFor() sets
            // nothing for them), so the client falls back to this generic
            // Eloquent timestamp rather than a named domain fact. It is not
            // authoritative and must not be read as one elsewhere.
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A patient's own appointment.
 *
 * `queue_number` and `expected_time` are always null. This is deliberate, not an
 * oversight:
 *
 *  - `queue_number` is assigned at booking creation (Scheduling Spec §5), and
 *    booking creation is not implemented yet. §5 requires that a patient never
 *    sees a number that is later replaced, so surfacing the stored value now
 *    would be worse than surfacing nothing.
 *  - `expected_time` needs the placement map (§6.3.2) and the accumulated delay
 *    (§12.3), neither of which is wired up yet.
 *
 * Neither is blocked by an unapproved rule any more: Spec v6 leaves nothing
 * UNRESOLVED, `visits.queue_number` is nullable, and `visits.sort_key` exists.
 * What remains is implementation.
 *
 * Both keys are present so the client contract stays stable when the values
 * start arriving.
 *
 * @mixin Visit
 */
class VisitResource extends JsonResource
{
    /**
     * Internal status → the value a patient is allowed to see.
     *
     * `deferred` is a staff-facing internal term meaning "turn passed, patient
     * present and waiting" (Scheduling Spec §10). CLAUDE.md §6 and
     * PATIENT_API_DOCS §9 both require the Patient API to publish a safe
     * representation instead of the raw enum, so it surfaces as `late`.
     *
     * The underlying state is unchanged: a late patient keeps their queue number
     * and is never auto-moved, auto-renumbered, or auto-marked a no-show.
     *
     * @var array<string, string>
     */
    private const PATIENT_FACING_STATUS = ['deferred' => 'late'];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'clinic' => $this->relationLoaded('clinic') && $this->clinic
                ? new PublicClinicResource($this->clinic)
                : null,
            'session' => $this->relationLoaded('sessionVisit') && $this->sessionVisit ? [
                'session_date' => $this->sessionVisit->session_date,
                'start_time' => substr((string) $this->sessionVisit->start_time, 0, 5),
                'end_time' => substr((string) $this->sessionVisit->end_time, 0, 5),
                'status' => $this->sessionVisit->status,
            ] : null,
            'status' => self::PATIENT_FACING_STATUS[$this->status] ?? $this->status,
            'booking_channel' => $this->booking_channel,
            'attendee_name' => $this->attendee_name,
            'queue_number' => null,
            'expected_time' => null,
            'booked_at' => $this->booked_at?->toIso8601String(),
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
        ];
    }
}

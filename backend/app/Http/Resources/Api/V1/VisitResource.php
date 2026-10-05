<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A patient's own appointment.
 *
 * `queue_number` is the stored value, assigned at booking creation (Scheduling
 * Spec §5) and permanent once assigned — a patient is never shown a number that
 * is later replaced. It is `null` for a patient inserted by staff *between* two
 * appointments that already hold numbers, who receives theirs when called
 * (§8.5); for an appointment that left its place (cancelled, no-show, postponed
 * away — §8.3.2); and, since v11 (§10), for an appointment examined out of turn,
 * which gave up its number and place and is `in_progress` or `completed`.
 * Clients render the approved "assigned when you are called" copy only for a
 * waiting appointment, and must never substitute a placeholder or the array
 * index.
 *
 * `expected_time` is derived on read (§12) and never stored (§20.2 F5). It may
 * stay the same or move later, never earlier (§12.6).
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

    /**
     * The same remap this resource applies to `status` below, exposed so
     * PATIENT_SSE_DOCS.md's `visit.changed` event can publish the identical
     * patient-facing value rather than duplicating the mapping
     * (App\Listeners\Realtime\PublishVisitChanged).
     */
    public static function patientFacingStatus(string $status): string
    {
        return self::PATIENT_FACING_STATUS[$status] ?? $status;
    }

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
            'status' => self::patientFacingStatus($this->status),
            'booking_channel' => $this->booking_channel,
            'attendee_name' => $this->attendee_name,
            'queue_number' => $this->queue_number,
            'expected_time' => app(ExpectedTimeResolver::class)->forVisit($this->resource)?->toIso8601String(),
            'session_state' => $this->sessionState(),
            'booked_at' => $this->booked_at?->toIso8601String(),
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
        ];
    }

    /**
     * The patient resource is also used by the session-authenticated web API,
     * so both web and mobile receive the same server-derived state.
     *
     * @return array{doctor_started: bool, delay_minutes: int, message: string}|null
     */
    private function sessionState(): ?array
    {
        if (! $this->relationLoaded('sessionVisit') || ! $this->sessionVisit) {
            return null;
        }

        $plannedStart = app(SessionSchedule::class)->plannedStartAt(
            (string) $this->sessionVisit->session_date,
            (string) $this->sessionVisit->start_time,
            $this->clinic?->timezone,
        );

        return app(SessionDelayService::class)->patientState(
            $this->sessionVisit,
            $plannedStart,
        );
    }
}

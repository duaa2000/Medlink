<?php

namespace App\Http\Resources\Api\V1;

use App\Models\SessionVisit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * A session as shown to clinic staff.
 *
 * Capacity counters are supplied by SessionCapacityCalculator rather than
 * computed here — they are domain formulas, not presentation.
 *
 * max_patients and advance_booking_quota are the values snapshotted onto the
 * session when it was materialized, not the template's current values, so
 * editing a template never retroactively changes a day already in progress.
 *
 * @mixin SessionVisit
 */
class SessionVisitResource extends JsonResource
{
    /**
     * @param  array<string, mixed>|null  $capacity
     */
    public function __construct($resource, private readonly ?array $capacity = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $base = [
            'id' => $this->id,
            'clinic_id' => $this->clinic_id,
            'schedule_template_id' => $this->schedule_template_id,
            'session_date' => $this->session_date,
            'start_time' => substr((string) $this->start_time, 0, 5),
            'end_time' => substr((string) $this->end_time, 0, 5),
            'status' => $this->status,
            'is_over_capacity' => $this->is_over_capacity,
            // Informational only. Spec §15: the planned end is never a deadline,
            // nothing auto-completes, and no warning is required for passing it.
            'is_past_planned_end' => $this->isPastPlannedEnd(),
        ];

        return $this->capacity === null
            ? $base
            : [...$base, 'capacity' => $this->capacity];
    }

    private function isPastPlannedEnd(): bool
    {
        if (! $this->session_date || ! $this->end_time) {
            return false;
        }

        $plannedEnd = Carbon::parse(
            substr((string) $this->session_date, 0, 10).' '.substr((string) $this->end_time, 0, 8)
        );

        return $plannedEnd->isPast();
    }
}

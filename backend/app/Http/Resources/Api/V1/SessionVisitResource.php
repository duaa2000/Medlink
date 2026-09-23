<?php

namespace App\Http\Resources\Api\V1;

use App\Models\SessionVisit;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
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
            // Informational only. Spec §15: the planned end is never a deadline,
            // nothing auto-completes, and no warning is required for passing it.
            'is_past_planned_end' => $this->isPastPlannedEnd(),

            // Spec §7.6. `actual_started_at` is the only signal that
            // examinations have begun — never the clock, and never the status,
            // which says nothing about whether the doctor arrived.
            'planned_start_at' => $this->plannedStart()->toIso8601String(),
            'actual_started_at' => $this->actual_started_at?->toIso8601String(),
            'is_started' => $this->actual_started_at !== null,
            'delay_minutes' => $this->delayMinutes(),
            'can_start' => $this->canStart(),
        ];

        return $this->capacity === null
            ? $base
            : [...$base, 'capacity' => $this->capacity];
    }

    private function plannedStart(): CarbonImmutable
    {
        return app(SessionSchedule::class)->plannedStartAt(
            (string) $this->session_date,
            (string) $this->start_time,
            $this->clinic?->timezone,
        );
    }

    /**
     * While unstarted, the accruing pre-start delay in whole five-minute steps
     * (Spec §12.3a). Once started, the value frozen at that moment — which is
     * what every later Expected Time is built on.
     */
    private function delayMinutes(): int
    {
        if ($this->actual_started_at !== null) {
            return app(SessionDelayService::class)->startedDelayMinutes(
                (int) $this->accumulated_delay_seconds,
            );
        }

        return app(SessionDelayService::class)->preStartDelayMinutes(
            $this->plannedStart(),
            CarbonImmutable::now(),
        );
    }

    /**
     * Whether the Start action would be accepted right now. Clients drive the
     * button's enabled state from this rather than doing their own clock
     * arithmetic — the server owns the clinic's timezone and the real state.
     */
    private function canStart(): bool
    {
        return $this->status === 'open'
            && $this->actual_started_at === null
            && ! CarbonImmutable::now()->lessThan($this->plannedStart());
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

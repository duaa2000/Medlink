<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One weekly working-hours entry on the public doctor profile.
 *
 * @mixin ScheduleTemplate
 */
class WorkingHoursResource extends JsonResource
{
    public function __construct($resource, private readonly Clinic $clinic)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'day_of_week' => $this->day_of_week,
            'start_time' => $this->formatTime($this->start_time),
            'end_time' => $this->formatTime($this->end_time),
            'daily_booking_opening_time' => $this->dailyBookingOpeningTime(),
        ];
        // max_patients and advance_booking_quota are withheld: capacity is
        // internal booking configuration, staff-only (STAFF_API_DOCS §5).
    }

    /**
     * The clock time on this day when daily booking opens.
     *
     * Derived per entry, not per clinic: the offset counts back from each
     * session's own planned start, so a clinic with a morning and an evening
     * session has two different opening times.
     *
     * Scheduling Spec §7.1 allows the window to open on the previous day, in
     * which case the offset exceeds a full day and the clock time returned is
     * the previous day's. Only the time-of-day is exposed; the calendar day it
     * falls on is not modelled here.
     */
    private function dailyBookingOpeningTime(): ?string
    {
        if (! $this->clinic->daily_booking_enabled) {
            return null;
        }

        $offset = $this->clinic->daily_booking_opens_minutes_before;

        if ($offset === null) {
            return null;
        }

        return Carbon::createFromFormat('H:i:s', $this->normalizeTime($this->start_time))
            ->subMinutes((int) $offset)
            ->format('H:i');
    }

    private function formatTime(?string $value): ?string
    {
        return $value === null ? null : substr($this->normalizeTime($value), 0, 5);
    }

    /**
     * `time` columns come back as H:i:s, but a factory or a form may supply H:i.
     */
    private function normalizeTime(string $value): string
    {
        return strlen($value) === 5 ? $value.':00' : $value;
    }
}

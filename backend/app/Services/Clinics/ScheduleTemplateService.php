<?php

namespace App\Services\Clinics;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Weekly working-hours templates.
 *
 * Overlap is re-checked inside the transaction, not only in the Form Request:
 * two staff members submitting adjacent windows at the same moment would both
 * pass request-level validation. Overlapping templates on one weekday make
 * chronological session selection ambiguous (Booking Policy §8).
 */
class ScheduleTemplateService
{
    public function create(Clinic $clinic, array $attributes): ScheduleTemplate
    {
        return DB::transaction(function () use ($clinic, $attributes) {
            $this->assertNoOverlap($clinic, $attributes, ignoreId: null);

            return ScheduleTemplate::query()->create([
                ...$attributes,
                // Never taken from the request: the clinic comes from the token.
                'clinic_id' => $clinic->id,
            ]);
        });
    }

    public function update(ScheduleTemplate $template, array $attributes): ScheduleTemplate
    {
        return DB::transaction(function () use ($template, $attributes) {
            $clinic = $template->clinic;

            $this->assertNoOverlap(
                $clinic,
                [...$template->only(['day_of_week', 'start_time', 'end_time']), ...$attributes],
                ignoreId: $template->id,
            );

            $template->update($attributes);

            return $template->fresh();
        });
    }

    /**
     * Soft delete. Sessions already generated from this template keep their own
     * snapshotted capacity and are untouched, so removing a template never
     * disturbs a day that is already booked or running.
     */
    public function delete(ScheduleTemplate $template): void
    {
        $template->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertNoOverlap(Clinic $clinic, array $attributes, ?int $ignoreId): void
    {
        $start = $this->normalizeTime((string) $attributes['start_time']);
        $end = $this->normalizeTime((string) $attributes['end_time']);

        $overlaps = ScheduleTemplate::query()
            ->where('clinic_id', $clinic->id)
            ->where('day_of_week', $attributes['day_of_week'])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            // Half-open intervals: a template ending at 13:00 and another
            // starting at 13:00 are adjacent, not overlapping.
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start)
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'start_time' => ['يتعارض هذا الدوام مع دوام آخر في نفس اليوم.'],
            ]);
        }
    }

    private function normalizeTime(string $value): string
    {
        return strlen($value) === 5 ? $value.':00' : $value;
    }
}

<?php

namespace App\Services\Sessions;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Materializes the concrete session row for a templated day.
 *
 * Booking Policy §8: sessions are only ever generated from schedule templates.
 * This service never invents one outside a template, and never chooses a date
 * the template does not cover.
 *
 * It performs no scheduling mathematics — no ordering, no distribution, no
 * Expected Time. It only ensures the row exists so capacity can be counted
 * against it.
 */
class SessionProvisioner
{
    /**
     * @var array<string, int>
     */
    private const WEEKDAYS = [
        'sunday' => Carbon::SUNDAY,
        'monday' => Carbon::MONDAY,
        'tuesday' => Carbon::TUESDAY,
        'wednesday' => Carbon::WEDNESDAY,
        'thursday' => Carbon::THURSDAY,
        'friday' => Carbon::FRIDAY,
        'saturday' => Carbon::SATURDAY,
    ];

    /**
     * Idempotent: concurrent callers converge on one row.
     *
     * Capacity is snapshotted from the template at creation and never refreshed,
     * so editing a template cannot retroactively change a day that is already
     * running or already booked. The consultation duration is snapshotted from
     * the clinic for the same reason (Spec §12.1).
     */
    public function ensureSessionFor(Clinic $clinic, ScheduleTemplate $template, Carbon $date): SessionVisit
    {
        $this->assertTemplateBelongsToClinic($clinic, $template);
        $this->assertDateMatchesTemplateWeekday($template, $date);

        return DB::transaction(function () use ($clinic, $template, $date) {
            $existing = SessionVisit::query()
                ->where('clinic_id', $clinic->id)
                ->where('session_date', $date->toDateString())
                ->where('start_time', $template->start_time)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            // The unique index (clinic_id, session_date, start_time, is_active)
            // is the final guard if two requests race past the lock.
            return SessionVisit::query()->create([
                'clinic_id' => $clinic->id,
                'schedule_template_id' => $template->id,
                'session_date' => $date->toDateString(),
                'start_time' => $template->start_time,
                'end_time' => $template->end_time,
                'max_patients' => $template->max_patients,
                'advance_booking_quota' => $template->advance_booking_quota,
                // Snapshotted from the clinic, not the template, which has no
                // duration of its own. Frozen for the same reason capacity is
                // (Spec §12.1): `D` drives Expected Time, so letting a later
                // settings change reach a session already booked could compute
                // earlier times for patients who have been given later ones.
                'consultation_duration_minutes' => $clinic->standard_appointment_duration_minutes,
                'is_over_capacity' => false,
                'status' => 'open',
            ]);
        });
    }

    /**
     * Every sitting a clinic runs on one date, materializing whichever are
     * missing. Ordered by start time; empty when the weekday is unscheduled.
     *
     * All sittings, not just the earliest: a clinic running a morning and an
     * evening surgery would otherwise leave the second permanently
     * unmaterialized, since `GET /sessions/by-date` answers with the earliest
     * and nothing else would ever reach the other one.
     *
     * Idempotent for the same reason ensureSessionFor() is — an existing row is
     * returned untouched, so calling this twice creates nothing and rewrites no
     * snapshot.
     *
     * @return Collection<int, SessionVisit>
     */
    public function ensureSessionsForDate(Clinic $clinic, Carbon $date): Collection
    {
        return ScheduleTemplate::query()
            ->where('clinic_id', $clinic->id)
            ->where('day_of_week', $this->dayOfWeekFor($date))
            ->orderBy('start_time')
            ->get()
            ->map(fn (ScheduleTemplate $template) => $this->ensureSessionFor($clinic, $template, $date))
            ->values();
    }

    /**
     * The already-materialized session for a template on a date, if any.
     *
     * For read paths that must not create rows — the availability *window*
     * (PATIENT_API_DOCS §7.3), which describes up to 180 days and would
     * otherwise materialize a whole calendar for one browse.
     */
    public function findExisting(Clinic $clinic, ScheduleTemplate $template, Carbon $date): ?SessionVisit
    {
        return SessionVisit::query()
            ->where('clinic_id', $clinic->id)
            ->where('session_date', $date->toDateString())
            ->where('start_time', $template->start_time)
            ->first();
    }

    public function weekdayFor(string $dayOfWeek): int
    {
        return self::WEEKDAYS[$dayOfWeek] ?? throw new InvalidArgumentException("Unknown day_of_week [{$dayOfWeek}].");
    }

    public function dayOfWeekFor(Carbon $date): string
    {
        return strtolower($date->englishDayOfWeek);
    }

    private function assertTemplateBelongsToClinic(Clinic $clinic, ScheduleTemplate $template): void
    {
        if ($template->clinic_id !== $clinic->id) {
            throw new InvalidArgumentException('The schedule template does not belong to this clinic.');
        }
    }

    private function assertDateMatchesTemplateWeekday(ScheduleTemplate $template, Carbon $date): void
    {
        if ($date->dayOfWeek !== $this->weekdayFor($template->day_of_week)) {
            throw new InvalidArgumentException(
                "Date {$date->toDateString()} is not a {$template->day_of_week}."
            );
        }
    }
}

<?php

namespace App\Services\Sessions;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use Illuminate\Database\UniqueConstraintViolationException;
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
     *
     * **Double-checked locking.** This method runs on every
     * `GET /sessions/by-date/{date}` (`STAFF_API_DOCS.md` §7.1) — the staff
     * queue screen's initial load, its periodic poll, and every SSE-triggered
     * refresh — yet the overwhelming majority of calls find the session
     * already materialized. Before this restructuring, every one of those
     * calls unconditionally opened a transaction and took `lockForUpdate()`,
     * contending with the same row lock every booking, cancellation, status
     * change, postponement, and session-lifecycle write also takes
     * (`BookingService`, `VisitStatusService`, `SessionLifecycleService`,
     * `PostponementService`) — a read-heavy, frequently-polled path
     * serializing against every write in the clinic.
     *
     * The common case is now a plain, unlocked read via `findExisting()`,
     * which never contends with anything. Only a genuine first-time creation
     * enters the transaction and takes the lock — and even then, re-checks
     * under it, since another request may have created the row in the gap
     * between the unlocked read above and this transaction starting. The
     * unique index (`clinic_id`, `session_date`, `start_time`, `is_active`)
     * remains the final guard if two requests race past *both* checks —
     * exactly as the pre-existing comment on the create() call already said
     * of the lock alone: a locking `SELECT` that matches zero rows does not
     * itself guarantee exclusivity under every isolation level, so the index
     * was already the true backstop, not a change introduced here.
     *
     * No write-path locking is touched by this change: booking creation,
     * session start, postponement, and every other write in Scheduling Spec
     * §17/§21.8 still lock the session row exactly as they did before.
     */
    public function ensureSessionFor(Clinic $clinic, ScheduleTemplate $template, Carbon $date): SessionVisit
    {
        $this->assertTemplateBelongsToClinic($clinic, $template);
        $this->assertDateMatchesTemplateWeekday($template, $date);

        $existing = $this->findExisting($clinic, $template, $date);

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($clinic, $template, $date) {
            // The clinic may have been deleted by an admin since this request
            // read it. Its deletion locks the clinic row and then its sessions,
            // so taking the same lock first (clinic, then session) either waits
            // for it and finds the clinic gone, or finishes before it starts and
            // is removed with it. Without this a poll racing the deletion could
            // leave a live session behind for a clinic that no longer exists.
            // Only the rare creation path pays for it; the hot read path above
            // stays lock-free.
            Clinic::query()->lockForUpdate()->findOrFail($clinic->id);

            // Re-checked under the lock: another request may have created
            // the row between the unlocked read above and this transaction
            // starting. Only a genuine creation ever reaches this lock.
            $existing = SessionVisit::query()
                ->where('clinic_id', $clinic->id)
                ->where('session_date', $date->toDateString())
                ->where('start_time', $template->start_time)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            try {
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
            } catch (UniqueConstraintViolationException) {
                // Lost the race: another request's create() committed between
                // our own locked re-check above and this insert. The unique
                // index is the final guard — re-fetch the row it now protects.
                return SessionVisit::query()
                    ->where('clinic_id', $clinic->id)
                    ->where('session_date', $date->toDateString())
                    ->where('start_time', $template->start_time)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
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

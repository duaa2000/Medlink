<?php

namespace App\Services\Availability;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Services\Sessions\SessionCapacityCalculator;
use App\Services\Sessions\SessionProvisioner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Patient-facing availability — Advance-booking capacity only.
 *
 * Everything this service reports about capacity is **Advance** capacity. It is
 * never Daily Capacity and never total operational capacity:
 *
 *   - Total Appointment Capacity (`C`) is the session's planned total. Staff see
 *     it; a patient choosing an Advance slot cannot book against it directly.
 *   - Daily Capacity (`DC = C − A`, Scheduling Spec §6.1) is never reported
 *     here. It is not exposed at all before the Daily window opens: unused Daily
 *     capacity is not reserved for the patient and must not be presented as
 *     bookable (§7.7, invariant 16).
 *   - Advance capacity is bounded by the Advance Quota and by `C` (§18.1) — see
 *     SessionCapacityCalculator::remainingAdvanceCapacity().
 *
 * What this service deliberately does NOT do:
 *   - no ordering, positions, or queue numbers;
 *   - no Expected Time;
 *   - no selectable slot times.
 *
 * It does report the Daily window's state per session, including `closes_at`
 * and `is_open_now` — see DailyBookingWindow, which owns that determination.
 *
 * Results are never cached: Booking Policy §7 requires the window to be
 * recalculated on every request, because capacity changes continuously.
 */
class AvailabilityWindowService
{
    /**
     * Booking Policy §7: an absolute calendar bound on how far the scan looks,
     * so a clinic with sparse availability cannot make the search run away.
     */
    public const CALENDAR_CAP_DAYS = 180;

    public function __construct(
        private readonly SessionProvisioner $provisioner,
        private readonly SessionCapacityCalculator $capacity,
        private readonly DailyBookingWindow $dailyWindow,
    ) {}

    /**
     * The nearest N days that can still take an Advance booking.
     *
     * A day is returned only if at least one of its sessions is Advance-bookable:
     * the session is open, its Daily window has not opened yet (§2 — an Advance
     * booking is by definition created before that moment), and Advance capacity
     * remains.
     *
     * Days that are unscheduled, or whose every session has exhausted its Advance
     * capacity, or whose Daily window has already opened, are skipped entirely and
     * do **not** consume one of the N slots — so the result is the nearest N
     * genuinely Advance-bookable days, not the next N calendar days (§7).
     *
     * @return array{
     *     window_days: int,
     *     calendar_cap_date: string,
     *     no_availability: bool,
     *     days: list<array<string, mixed>>
     * }
     */
    public function availableDays(Clinic $clinic, Carbon $today, ?Carbon $now = null): array
    {
        $now ??= Carbon::now($clinic->timezone ?: config('app.timezone'));

        $windowDays = max(1, (int) ($clinic->advance_booking_window_days ?: 7));
        $cursor = $today->copy()->startOfDay();
        $capDate = $today->copy()->startOfDay()->addDays(self::CALENDAR_CAP_DAYS);

        $templates = $this->templatesFor($clinic);
        $days = [];

        while (count($days) < $windowDays && $cursor->lessThanOrEqualTo($capDate)) {
            $day = $this->describeDay($clinic, $templates, $cursor, $now);

            if ($day !== null) {
                $days[] = $day;
            }

            $cursor->addDay();
        }

        return [
            'window_days' => $windowDays,
            'calendar_cap_date' => $capDate->toDateString(),
            // A normal 200 with an empty list, not an error: the client shows
            // "no appointments currently available, please try again later".
            'no_availability' => $days === [],
            'days' => $days,
        ];
    }

    /**
     * One specific date, for the drill-down after the patient picks a day.
     *
     * Unlike availableDays(), this does **not** filter: every scheduled session
     * on the date is returned, including ones with no Advance capacity left and
     * ones whose Daily window has opened. The patient asked about this date
     * specifically, so the honest answer is the session plus the reason it is not
     * Advance-bookable — which is what the `daily_booking` block carries.
     *
     * @return array<string, mixed>
     */
    public function sessionsForDate(Clinic $clinic, Carbon $date, ?Carbon $now = null): array
    {
        $now ??= Carbon::now($clinic->timezone ?: config('app.timezone'));

        $templates = $this->templatesFor($clinic)
            ->where('day_of_week', $this->provisioner->dayOfWeekFor($date));

        return [
            'date' => $date->toDateString(),
            'day_of_week' => $this->provisioner->dayOfWeekFor($date),
            // §7.4 materializes. The patient has chosen this date and the next
            // thing they do is book it, and booking needs a real
            // `session_visit_id` — so the row is created here rather than
            // leaving the client holding a null it cannot use.
            'sessions' => $templates
                ->map(fn (ScheduleTemplate $t) => $this->describeSession($clinic, $t, $date, $now, detailed: true, materialize: true))
                ->values()
                ->all(),
        ];
    }

    public function isWithinBookingWindow(Clinic $clinic, Carbon $today, Carbon $date, ?Carbon $now = null): bool
    {
        foreach ($this->availableDays($clinic, $today, $now)['days'] as $day) {
            if ($day['date'] === $date->toDateString()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, ScheduleTemplate>
     */
    private function templatesFor(Clinic $clinic): Collection
    {
        return ScheduleTemplate::query()
            ->where('clinic_id', $clinic->id)
            ->orderBy('start_time')
            ->get();
    }

    /**
     * Null when no session on this date can take an Advance booking, so the
     * caller skips the day without consuming one of the N window slots.
     *
     * @param  Collection<int, ScheduleTemplate>  $templates
     * @return array<string, mixed>|null
     */
    private function describeDay(Clinic $clinic, Collection $templates, Carbon $date, Carbon $now): ?array
    {
        $dayOfWeek = $this->provisioner->dayOfWeekFor($date);
        $forDay = $templates->where('day_of_week', $dayOfWeek);

        if ($forDay->isEmpty()) {
            return null;
        }

        // §7.3 stays virtual: it scans up to 180 days to find the nearest N
        // bookable ones, so materializing here would create a row for every
        // templated day in the horizon just because someone browsed. The
        // patient picks a day and calls §7.4, which materializes the one they
        // actually chose. `session_visit_id` may therefore be null here, which
        // §7.3 already documents.
        $sessions = $forDay
            ->map(fn (ScheduleTemplate $t) => $this->describeSession($clinic, $t, $date, $now, detailed: false, materialize: false))
            ->filter(fn (array $session) => $session['accepting_bookings'])
            ->values()
            ->all();

        return $sessions === [] ? null : [
            'date' => $date->toDateString(),
            'day_of_week' => $dayOfWeek,
            'sessions' => $sessions,
        ];
    }

    /**
     * @param  bool  $detailed  Whether to include the counts and window block
     *                          that only the single-date view (§7.4) returns.
     * @param  bool  $materialize  Whether to create the session row if the day
     *                             is templated but has none yet. True only for
     *                             §7.4 — see the callers for why.
     *
     * When not materializing, an absent session is described from its template
     * and its id is null: no bookings can exist yet, and the client must treat
     * it as bookable without fabricating an id.
     * @return array<string, mixed>
     */
    private function describeSession(
        Clinic $clinic,
        ScheduleTemplate $template,
        Carbon $date,
        Carbon $now,
        bool $detailed,
        bool $materialize,
    ): array {
        $session = $materialize
            ? $this->provisioner->ensureSessionFor($clinic, $template, $date)
            : $this->provisioner->findExisting($clinic, $template, $date);

        $dateString = $date->toDateString();

        // Read wholly from the session when one exists, wholly from the template
        // otherwise. Never field-by-field coalescing: a materialized session
        // snapshots its own capacity and times, and mixing the two sources would
        // describe a session that does not exist - a template's later edit does
        // not reach a day already generated.
        $source = $session ?? $template;

        $startTime = (string) $source->start_time;
        $endTime = (string) $source->end_time;
        $maxPatients = $source->max_patients;
        $advanceQuota = $source->advance_booking_quota;
        $status = $session?->status ?? 'open';

        $activeCount = $session ? $this->capacity->activeCount($session) : 0;
        $advanceCount = $session ? $this->capacity->advanceCount($session) : 0;

        $remainingAdvance = $this->capacity->remainingAdvanceCapacity(
            $maxPatients,
            $advanceQuota,
            $activeCount,
            $advanceCount,
            (bool) $clinic->daily_booking_enabled,
        );

        // §2: an Advance booking is one created before the Daily window opens.
        // After that moment the remaining allocation is Daily, not Advance.
        $advanceStillOpen = $this->dailyWindow->advanceStillOpen($clinic, $dateString, $startTime, $now);

        // remainingAdvanceCapacity() is always a number now that capacity is
        // mandatory, so there is no unbounded case to admit here.
        $acceptingAdvance = $status === 'open'
            && $advanceStillOpen
            && $remainingAdvance > 0;

        $base = [
            'session_visit_id' => $session?->id,
            'start_time' => substr($startTime, 0, 5),
            'end_time' => substr($endTime, 0, 5),
            // Reported so a client can show "12 advance places, 3 left" without
            // inferring the ceiling from the remainder.
            'advance_booking_quota' => $advanceQuota,
            // Advance-booking capacity only. Zero once the Daily window opens,
            // because Advance is no longer reachable at all.
            'remaining_capacity' => $advanceStillOpen ? $remainingAdvance : 0,
            'accepting_bookings' => $acceptingAdvance,
        ];

        if (! $detailed) {
            return $base;
        }

        return [
            ...$base,
            'status' => $status,
            'max_patients' => $maxPatients,
            'booked_count' => $activeCount,
            'advance_booked_count' => $advanceCount,
            // §7.2's third close trigger is "no position remains", which is the
            // same comparison booking creation makes under the session lock.
            'daily_booking' => $this->dailyWindow->describe(
                $clinic,
                $dateString,
                $startTime,
                $endTime,
                $now,
                capacityRemaining: $activeCount < (int) $maxPatients,
            ),
        ];
    }
}

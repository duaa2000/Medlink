<?php

namespace App\Services\Availability;

use App\Enums\DailyWindowState;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Support\Carbon;

/**
 * State of a session's Daily booking window.
 *
 * Deliberately reports only what the approved specification defines, and returns
 * `null` for the rest rather than guessing.
 *
 * **Defined — `opens_at`.** Scheduling Spec §7.1: the opening time is configured
 * by the clinic employee and may fall on the previous day or the same day. Two
 * configurations express that choice and a clinic uses exactly one — a fixed
 * wall-clock time (`daily_booking_opens_at` + `daily_booking_opens_days_before`),
 * or an offset from the session's planned start
 * (`daily_booking_opens_minutes_before`). See opensAt() for which wins and why.
 * This is the same derivation already published as `daily_booking_opening_time`
 * on the public doctor profile, so that value follows whichever shape is set.
 *
 * **Defined — `closes_at`.** Spec §7.2 closes the window at the *earliest* of
 * three events. Two are now determinable and the third does not exist yet:
 *
 *   1. **Session midpoint** — settled as half the session's *planned* duration
 *      from its *planned* start. A late doctor does not push it later, and a
 *      session that never started does not suspend it: the closing time has to
 *      be a fixed point known in advance.
 *   2. **Staff stopping intake** — an explicit employee decision. Nothing
 *      persists one and no endpoint offers it, so this trigger cannot fire. It
 *      is absent rather than unresolved; adding it needs a control first.
 *   3. **Daily Capacity reached** — with the placement map (§6.3.2) this is
 *      simply "no unclaimed position remains". A Daily booking may take any
 *      unclaimed position, including an Advance-labelled one nobody filled,
 *      which is what reproduces `DC = C − A` (§6.1) without needing the
 *      historical Advance count the old note said was unavailable.
 *
 * `clinics.daily_booking_closes_minutes_before` is still NOT the answer:
 * Booking Policy §4 states it describes when the window *would* close under
 * normal circumstances and "does not force-close Daily booking". Publishing it
 * as `closes_at` would present a nominal value as an authoritative one.
 */
class DailyBookingWindow
{
    public function __construct(private readonly SessionSchedule $schedule) {}

    /**
     * Scheduling Spec §7.1–§7.2 — where a session sits relative to its window.
     *
     * This is the answer `BookingChannelResolver` needs, so the two triggers
     * that can fire live here rather than being re-derived per caller.
     *
     * @param  bool  $capacityRemaining  Whether any position is still unclaimed.
     *                                   Passed in rather than counted here: the
     *                                   caller holds the session lock and has
     *                                   already counted, and counting twice
     *                                   invites the two answers to disagree.
     */
    public function state(
        Clinic $clinic,
        SessionVisit $session,
        Carbon $now,
        bool $capacityRemaining,
    ): DailyWindowState {
        if (! $clinic->daily_booking_enabled) {
            return DailyWindowState::Disabled;
        }

        $opensAt = $this->opensAt($clinic, (string) $session->session_date, (string) $session->start_time);

        // An enabled window with no configured opening offset has no opening
        // moment. Reported as not-yet-open, the conservative reading: a patient
        // is refused Daily rather than handed capacity the clinic never opened.
        if ($opensAt === null || $now->lessThan($opensAt)) {
            return DailyWindowState::NotYetOpen;
        }

        if (! $capacityRemaining) {
            return DailyWindowState::Closed;
        }

        return $now->lessThan($this->closesAt($session)) ? DailyWindowState::Open : DailyWindowState::Closed;
    }

    /**
     * The midpoint of the session's **planned** duration (Spec §7.2).
     *
     * Planned throughout: a session running late, or not started at all, does
     * not move it. That predictability is the point — staff and patients can
     * both know in advance when Daily intake stops.
     */
    public function closesAt(SessionVisit $session): Carbon
    {
        return $this->midpointOf(
            (string) $session->session_date,
            (string) $session->start_time,
            (string) $session->end_time,
            $session->clinic?->timezone,
        );
    }

    /**
     * The same midpoint for a session that has not been materialized yet.
     *
     * Availability describes a day from its template when no row exists, and a
     * read path must not create one — but the closing moment depends only on
     * the planned times, which the template already carries.
     */
    public function midpointOf(string $sessionDate, string $startTime, string $endTime, ?string $timezone): Carbon
    {
        $start = $this->schedule->plannedStartAt($sessionDate, $startTime, $timezone);
        $end = $this->schedule->plannedEndAt($sessionDate, $endTime, $timezone);

        $halfDuration = intdiv($end->getTimestamp() - $start->getTimestamp(), 2);

        return Carbon::createFromTimestamp($start->getTimestamp() + $halfDuration, $start->getTimezone());
    }

    /**
     * The Daily-window block of the availability payload (PATIENT_API_DOCS §7.4).
     *
     * `closes_at` reports the midpoint, the only trigger knowable in advance,
     * and is null exactly when there is no window to close — the same condition
     * that makes `opens_at` null. `is_open_now` reflects whichever trigger has
     * actually fired.
     *
     * §7.2's second trigger, staff stopping intake, has no field, control or
     * endpoint anywhere in MedLink, so it cannot fire and nothing here
     * synthesizes it. `undetermined` therefore stays empty: both values are
     * determined, and a trigger that does not exist is not an unknown.
     *
     * @param  bool  $capacityRemaining  Whether the session can still take a
     *                                   booking — §7.2's third trigger.
     * @return array{
     *     enabled: bool,
     *     opens_at: string|null,
     *     has_opened: bool|null,
     *     closes_at: string|null,
     *     is_open_now: bool,
     *     undetermined: list<string>
     * }
     */
    public function describe(
        Clinic $clinic,
        string $sessionDate,
        string $startTime,
        string $endTime,
        Carbon $now,
        bool $capacityRemaining,
    ): array {
        $enabled = (bool) $clinic->daily_booking_enabled;
        $opensAt = $this->opensAt($clinic, $sessionDate, $startTime);
        $closesAt = $enabled
            ? $this->midpointOf($sessionDate, $startTime, $endTime, $clinic->timezone)
            : null;

        return [
            'enabled' => $enabled,
            'opens_at' => $opensAt?->toIso8601String(),
            'has_opened' => $opensAt === null ? null : $now->greaterThanOrEqualTo($opensAt),
            'closes_at' => $closesAt?->toIso8601String(),
            'is_open_now' => $enabled
                && $opensAt !== null
                && $now->greaterThanOrEqualTo($opensAt)
                && $capacityRemaining
                && $closesAt !== null
                && $now->lessThan($closesAt),
            'undetermined' => [],
        ];
    }

    /**
     * Whether Advance booking is still reachable for this session.
     *
     * Scheduling Spec §2 defines an Advance booking as one created *before* the
     * Daily window opens. Once it has opened, no further Advance booking is
     * possible regardless of remaining Advance quota — the remainder becomes
     * Daily capacity (§6.1).
     *
     * With Daily booking disabled there is no window and therefore no boundary:
     * the whole capacity stays Advance (Booking Policy §6). An enabled window
     * with no configured opening offset has no defined opening moment, so it is
     * treated as not yet open — the conservative reading, which keeps Advance
     * available rather than silently closing a clinic's booking.
     */
    public function advanceStillOpen(Clinic $clinic, string $sessionDate, string $startTime, Carbon $now): bool
    {
        if (! $clinic->daily_booking_enabled) {
            return true;
        }

        $opensAt = $this->opensAt($clinic, $sessionDate, $startTime);

        if ($opensAt === null) {
            return true;
        }

        return $now->lessThan($opensAt);
    }

    /**
     * Whether the Daily window's opening moment has passed — independent of
     * capacity or the midpoint close. Staff are gated only by this (§7.7,
     * §9); unlike state(), it never falls back to "closed" once opened.
     */
    public function hasOpened(Clinic $clinic, string $sessionDate, string $startTime, Carbon $now): bool
    {
        $opensAt = $this->opensAt($clinic, $sessionDate, $startTime);

        return $opensAt !== null && $now->greaterThanOrEqualTo($opensAt);
    }

    /**
     * `null` when the clinic accepts no Daily bookings, or has configured no
     * opening at all — in both cases there is no opening moment to report.
     *
     * Two configurations express the same choice (Spec §7.1), and a clinic uses
     * exactly one of them:
     *
     *   1. `daily_booking_opens_at` (+ `daily_booking_opens_days_before`) — a
     *      fixed wall-clock time, identical on every working day regardless of
     *      when that day's session starts. `days_before` is 0 for that morning
     *      and 1 for the evening before.
     *   2. `daily_booking_opens_minutes_before` — an offset from *this*
     *      session's planned start, which therefore lands at a different clock
     *      time on a day that starts later.
     *
     * The clock time wins when set, because it is the more specific statement:
     * a clinic that named an hour meant that hour. Falling back to the offset
     * when it is null is what keeps every pre-existing clinic on exactly the
     * behaviour it had before the column existed.
     */
    private function opensAt(Clinic $clinic, string $sessionDate, string $startTime): ?Carbon
    {
        if (! $clinic->daily_booking_enabled) {
            return null;
        }

        $clockTime = $clinic->daily_booking_opens_at;

        if ($clockTime !== null && $clockTime !== '') {
            return $this->clinicInstantAt($clinic, $sessionDate, (string) $clockTime)
                ->subDays((int) $clinic->daily_booking_opens_days_before);
        }

        $offset = $clinic->daily_booking_opens_minutes_before;

        if ($offset === null) {
            return null;
        }

        return $this->clinicInstantAt($clinic, $sessionDate, $startTime)->subMinutes((int) $offset);
    }

    /**
     * A bare "HH:MM" or "HH:MM:SS" read as an instant on `$sessionDate` in the
     * clinic's own timezone. Used for both opening shapes — the session's
     * planned start, and a configured opening clock time.
     */
    private function clinicInstantAt(Clinic $clinic, string $sessionDate, string $clockTime): Carbon
    {
        $time = strlen($clockTime) === 5 ? $clockTime.':00' : $clockTime;

        return Carbon::parse(
            substr($sessionDate, 0, 10).' '.substr($time, 0, 8),
            $clinic->timezone ?: config('app.timezone'),
        );
    }
}

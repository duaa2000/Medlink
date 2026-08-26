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
 * by the clinic employee and may fall on the previous day or the same day. The
 * configuration is `clinics.daily_booking_opens_minutes_before`, counted back
 * from the session's planned start. This is the same derivation already published
 * as `daily_booking_opening_time` on the public doctor profile.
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
        $timezone = $session->clinic?->timezone;
        $date = (string) $session->session_date;

        $start = $this->schedule->plannedStartAt($date, (string) $session->start_time, $timezone);
        $end = $this->schedule->plannedEndAt($date, (string) $session->end_time, $timezone);

        $halfDuration = intdiv($end->getTimestamp() - $start->getTimestamp(), 2);

        return Carbon::createFromTimestamp($start->getTimestamp() + $halfDuration, $start->getTimezone());
    }

    /**
     * @return array{
     *     enabled: bool,
     *     opens_at: string|null,
     *     has_opened: bool|null,
     *     closes_at: null,
     *     is_open_now: null,
     *     undetermined: list<string>
     * }
     */
    public function describe(Clinic $clinic, string $sessionDate, string $startTime, Carbon $now): array
    {
        $opensAt = $this->opensAt($clinic, $sessionDate, $startTime);

        return [
            'enabled' => (bool) $clinic->daily_booking_enabled,
            'opens_at' => $opensAt?->toIso8601String(),
            'has_opened' => $opensAt === null ? null : $now->greaterThanOrEqualTo($opensAt),
            'closes_at' => null,
            'is_open_now' => null,
            // Named so a client can tell "not applicable" from "we do not know",
            // and so the gap is visible rather than looking like a bug.
            'undetermined' => $opensAt === null ? [] : ['closes_at', 'is_open_now'],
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
     * `null` when the clinic accepts no Daily bookings, or has not configured an
     * opening offset — in both cases there is no opening moment to report.
     */
    private function opensAt(Clinic $clinic, string $sessionDate, string $startTime): ?Carbon
    {
        if (! $clinic->daily_booking_enabled) {
            return null;
        }

        $offset = $clinic->daily_booking_opens_minutes_before;

        if ($offset === null) {
            return null;
        }

        return $this->sessionStart($clinic, $sessionDate, $startTime)->subMinutes((int) $offset);
    }

    private function sessionStart(Clinic $clinic, string $sessionDate, string $startTime): Carbon
    {
        $time = strlen($startTime) === 5 ? $startTime.':00' : $startTime;

        return Carbon::parse(
            substr($sessionDate, 0, 10).' '.substr($time, 0, 8),
            $clinic->timezone ?: config('app.timezone'),
        );
    }
}

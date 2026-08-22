<?php

namespace App\Services\Availability;

use App\Models\Clinic;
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
 * **Undetermined — `closes_at`.** Spec §7.2 closes the window at the *earliest*
 * of three events, and every one of them is currently unavailable:
 *
 *   1. Session midpoint — §20 item 8 is UNRESOLVED: whether the midpoint uses
 *      the *planned* duration or the *actual* elapsed duration when a session
 *      started late has not been decided.
 *   2. Staff stopping intake — an explicit employee action that nothing persists.
 *   3. Daily Capacity reached — `DC = C − A` where `A` is Advance bookings held
 *      *at the moment the window opened* (§6.1). That historical count is not
 *      stored, so `DC` cannot be reconstructed after the fact.
 *
 * `clinics.daily_booking_closes_minutes_before` is NOT the answer: Booking Policy
 * §4 (revised) states it describes when the window *would* close under normal
 * circumstances and explicitly "does not force-close Daily booking". Publishing
 * it as `closes_at` would present a nominal value as an authoritative one.
 *
 * **Undetermined — `is_open_now`.** It is the conjunction of "has opened" and
 * "has not closed". The second half is undetermined, so the whole is.
 */
class DailyBookingWindow
{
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

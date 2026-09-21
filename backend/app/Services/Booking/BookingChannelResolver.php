<?php

namespace App\Services\Booking;

use App\Enums\ChannelRefusal;
use App\Enums\DailyWindowState;

/**
 * Scheduling Spec §7.7 — classifies a booking as Advance or Daily, or refuses
 * it.
 *
 * Two rules the codebase has to keep straight, and which this class exists to
 * make hard to get wrong:
 *
 *  1. **The channel follows creation time, never the creator** (invariant 3).
 *     A staff-entered booking is *not* automatically Daily. Made before the
 *     window opens, it is an Advance booking like any other.
 *  2. **Patients and staff differ in their gate, not in their classification.**
 *     A patient may never create a Daily booking before the window opens
 *     (invariant 16), and has no route once it closes. Staff may add a patient
 *     at any time (§7.4, §9).
 *
 * Those are separate methods rather than one method with an actor flag, so the
 * divergence is visible in the call site and neither path can accidentally
 * inherit the other's gate.
 *
 * Pure: no I/O and no clock. The caller resolves the window state and the two
 * capacity questions and passes the answers in.
 */
class BookingChannelResolver
{
    /**
     * @param  bool  $isFutureSession  False means the session is today. A past
     *                                 session is rejected by the caller before
     *                                 reaching here; see `pastSession()`.
     * @param  bool  $hasAdvanceCapacity  Bounded by the Advance quota and by
     *                                    total capacity (§18.1).
     * @param  bool  $hasDailyCapacity  Daily Capacity per §6.1.
     */
    public function forPatient(
        bool $isFutureSession,
        DailyWindowState $windowState,
        bool $hasAdvanceCapacity,
        bool $hasDailyCapacity,
    ): ChannelDecision {
        // A future session is always Advance: the Daily window belongs to the
        // session's own day, so it cannot be open for a day that has not
        // arrived. Daily booking being disabled is treated identically, since
        // the whole capacity is then Advance (Booking Policy §6).
        if ($isFutureSession || $windowState === DailyWindowState::Disabled) {
            return $hasAdvanceCapacity
                ? ChannelDecision::advance()
                : ChannelDecision::refused(ChannelRefusal::NoAdvanceCapacityRemaining);
        }

        return match ($windowState) {
            // Invariant 16, and the reason a patient cannot simply be handed a
            // free Daily position: unused Daily capacity is not held on their
            // behalf and must not be offered early. Advance remains open to
            // them today until it runs out.
            DailyWindowState::NotYetOpen => $hasAdvanceCapacity
                ? ChannelDecision::advance()
                : ChannelDecision::refused(ChannelRefusal::DailyWindowNotYetOpen),

            DailyWindowState::Open => $hasDailyCapacity
                ? ChannelDecision::daily()
                : ChannelDecision::refused(ChannelRefusal::NoDailyCapacityRemaining),

            // No patient-facing route remains for today. Staff may still add
            // the patient manually, which is what the caller should say.
            DailyWindowState::Closed => ChannelDecision::refused(ChannelRefusal::DailyWindowClosed),

            DailyWindowState::Disabled => ChannelDecision::refused(ChannelRefusal::NoAdvanceCapacityRemaining),
        };
    }

    /**
     * Staff classification. Same creation-time rule, without the patient gate.
     *
     * Capacity is not consulted: a staff booking is never refused for exceeding
     * capacity (§9, §18.4). It is warned about and proceeds on explicit
     * confirmation, which is the caller's concern — conflating that with
     * classification is what produced the "staff bookings are Daily" mistake
     * this class guards against.
     */
    public function forStaff(bool $isFutureSession, bool $hasOpened): ChannelDecision
    {
        if ($isFutureSession) {
            return ChannelDecision::advance();
        }

        // Staff are gated only by whether the window has opened — never by
        // its later close or by capacity (§7.7, §9). Before it opens, the
        // booking is Advance; once opened, it stays Daily regardless of what
        // happens to the window afterward.
        return $hasOpened
            ? ChannelDecision::daily()
            : ChannelDecision::advance();
    }

    /**
     * Spec §7.7, final row. Separated because it is the one case that depends
     * on nothing but the date, and both actors are refused alike.
     */
    public function pastSession(): ChannelDecision
    {
        return ChannelDecision::refused(ChannelRefusal::SessionDateInPast);
    }
}

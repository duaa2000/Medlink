<?php

namespace App\Services\Sessions;

use App\Models\SessionVisit;
use App\Models\Visit;

/**
 * Live capacity counters for a session.
 *
 * The formulas live here rather than in a Resource because they are domain
 * rules, and because Scheduling Spec §18.2 explicitly superseded an earlier
 * definition of over-capacity — a rule that has already changed once needs a
 * single authoritative home and its own tests.
 *
 * Nothing here computes ordering, distribution, or Expected Time.
 */
class SessionCapacityCalculator
{
    /**
     * A cancelled appointment stops consuming capacity but keeps its row and its
     * queue number (Spec §11). Soft-deleted rows are excluded by the model scope.
     */
    private const INACTIVE_STATUSES = ['cancelled'];

    /**
     * @return array{
     *     max_patients: int|null,
     *     booked_count: int,
     *     remaining_capacity: int|null,
     *     advance_booking_quota: int|null,
     *     advance_count: int,
     *     daily_count: int,
     *     remaining_advance_quota: int|null,
     *     over_capacity_count: int
     * }
     */
    public function for(SessionVisit $session): array
    {
        $active = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotIn('status', self::INACTIVE_STATUSES);

        $bookedCount = (clone $active)->count();
        $advanceCount = (clone $active)->where('booking_channel', 'advance')->count();
        $dailyCount = (clone $active)->where('booking_channel', 'daily')->count();

        $maxPatients = $session->max_patients;
        $advanceQuota = $session->advance_booking_quota;

        return [
            'max_patients' => $maxPatients,
            'booked_count' => $bookedCount,
            // May go negative when over-capacity additions exist — that is real
            // information for staff, so it is not clamped. Never null: capacity
            // is mandatory, so there is always a number to subtract from.
            'remaining_capacity' => $maxPatients - $bookedCount,

            'advance_booking_quota' => $advanceQuota,
            // Channel counts are reporting only. They never affect ordering
            // (Spec §3 rule 2) and nothing here sorts by them.
            'advance_count' => $advanceCount,
            'daily_count' => $dailyCount,
            // The quota is a ceiling on Advance bookings, never a reserved block
            // (Spec §2). This reports headroom; it reserves nothing.
            'remaining_advance_quota' => $advanceQuota === null
                ? null
                : max(0, $advanceQuota - $advanceCount),

            // Spec §18.2: total-based, and reported as 0 rather than negative
            // when within capacity. Distinct from the per-booking
            // is_over_capacity flag, which is immutable history (§18.3).
            'over_capacity_count' => max(0, $bookedCount - $maxPatients),
        ];
    }

    /**
     * How many further **Advance** bookings this session can accept.
     *
     * Advance capacity is not total capacity and not Daily Capacity. Two
     * separate ceilings from Scheduling Spec §18.1 both apply, and the smaller
     * one governs:
     *
     *   - Advance Quota (`Q`) — "the maximum ceiling on Advance bookings",
     *     governing "how many Advance bookings may be accepted".
     *   - Total Appointment Capacity (`C`) — an Advance booking is still an
     *     appointment, so it cannot take the session past its planned total.
     *
     * `Q` is a ceiling, never a reserved block and never a floor (§2), so unused
     * Advance allocation is not held back — it simply stops being reachable as
     * Advance once the Daily window opens (§6.1), which the caller handles.
     *
     * When the clinic has Daily booking disabled, Booking Policy §6 is explicit:
     * "treat the entire capacity as Advance and do not split it." `Q` is then not
     * applied at all and the only bound is `C`.
     *
     * Never negative: an over-capacity session reports 0, not a deficit. Never
     * null either — `C` is mandatory, so there is always at least one ceiling
     * and the result is always a number. The previously unbounded case was
     * removed with the unlimited session itself.
     *
     * @param  bool  $dailyBookingEnabled  Whether the clinic splits capacity at all.
     */
    public function remainingAdvanceCapacity(
        int $maxPatients,
        ?int $advanceQuota,
        int $activeCount,
        int $advanceCount,
        bool $dailyBookingEnabled,
    ): int {
        $ceilings = [$maxPatients - $activeCount];

        if ($dailyBookingEnabled && $advanceQuota !== null) {
            $ceilings[] = $advanceQuota - $advanceCount;
        }

        return max(0, min($ceilings));
    }

    /**
     * Advance-channel bookings currently held on a session.
     */
    public function advanceCount(SessionVisit $session): int
    {
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('booking_channel', 'advance')
            ->whereNotIn('status', self::INACTIVE_STATUSES)
            ->count();
    }

    /**
     * Active (non-cancelled) appointments on a session.
     */
    public function activeCount(SessionVisit $session): int
    {
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotIn('status', self::INACTIVE_STATUSES)
            ->count();
    }
}

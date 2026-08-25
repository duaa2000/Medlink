<?php

namespace Tests\Unit\Services;

use App\Services\Sessions\SessionCapacityCalculator;
use PHPUnit\Framework\TestCase;

/**
 * The Advance-capacity ceiling rule, in isolation.
 *
 * Two ceilings from Scheduling Spec §18.1 both apply and the smaller governs:
 * the Advance Quota bounds how many Advance bookings may be accepted, and Total
 * Appointment Capacity bounds appointments overall. Booking Policy §6 removes the
 * quota from the picture entirely when Daily booking is disabled.
 */
class RemainingAdvanceCapacityTest extends TestCase
{
    private SessionCapacityCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new SessionCapacityCalculator;
    }

    private function remaining(
        int $maxPatients,
        ?int $advanceQuota,
        int $activeCount,
        int $advanceCount,
        bool $dailyEnabled = true,
    ): int {
        return $this->calculator->remainingAdvanceCapacity(
            $maxPatients,
            $advanceQuota,
            $activeCount,
            $advanceCount,
            $dailyEnabled,
        );
    }

    public function test_the_advance_quota_governs_while_it_is_the_tighter_ceiling(): void
    {
        // C = 20, Q = 12, 8 advance booked. Total capacity leaves 12 free, but
        // only 4 of those may be taken as Advance.
        $this->assertSame(4, $this->remaining(20, 12, 8, 8));
    }

    public function test_total_capacity_governs_when_it_is_the_tighter_ceiling(): void
    {
        // Q = 12 with 2 advance booked leaves 10 of quota, but the session as a
        // whole has only 3 places left — an Advance booking is still an
        // appointment, so 3 is the answer.
        $this->assertSame(3, $this->remaining(20, 12, 17, 2));
    }

    public function test_an_exhausted_quota_reports_zero_while_the_session_has_room(): void
    {
        // The distinction this whole change exists for: the session is far from
        // full, yet no further Advance booking is possible.
        $this->assertSame(0, $this->remaining(20, 12, 12, 12));
    }

    public function test_an_over_capacity_session_reports_zero_not_a_deficit(): void
    {
        $this->assertSame(0, $this->remaining(20, 12, 23, 12));
        $this->assertSame(0, $this->remaining(10, null, 15, 0));
    }

    public function test_disabling_daily_booking_makes_the_whole_capacity_advance(): void
    {
        // Booking Policy §6: "If Daily is disabled, treat the entire capacity as
        // Advance and do not split it." The quota is not applied at all.
        $this->assertSame(12, $this->remaining(20, 12, 8, 8, dailyEnabled: false));
    }

    public function test_the_quota_still_applies_when_daily_booking_is_enabled(): void
    {
        $this->assertSame(4, $this->remaining(20, 12, 8, 8, dailyEnabled: true));
    }

    public function test_an_unset_quota_leaves_total_capacity_as_the_only_bound(): void
    {
        $this->assertSame(12, $this->remaining(20, null, 8, 8));
    }

    /**
     * Total capacity is mandatory, so there is always at least one ceiling and
     * the answer is always a number. The previously unbounded case - a session
     * with neither a capacity nor a quota - was removed along with the
     * unlimited session itself, since Scheduling Spec 6.3.2 has no placement
     * map for one.
     */
    public function test_capacity_alone_always_provides_a_ceiling(): void
    {
        $this->assertSame(12, $this->remaining(20, null, 8, 8));
        $this->assertSame(0, $this->remaining(20, null, 20, 20));
    }

    public function test_a_zero_quota_accepts_no_advance_booking(): void
    {
        // A legitimate configuration: this session is Daily-only.
        $this->assertSame(0, $this->remaining(20, 0, 0, 0));
    }

    public function test_daily_bookings_consume_total_capacity_but_not_the_quota(): void
    {
        // 5 advance + 10 daily against C = 20, Q = 12. Quota headroom is 7, total
        // headroom is 5 — so 5, because the daily bookings consumed real places.
        $this->assertSame(5, $this->remaining(20, 12, 15, 5));
    }
}

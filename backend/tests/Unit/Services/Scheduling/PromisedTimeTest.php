<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\PlacementRoute;
use App\Models\SessionVisit;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PlacementResult;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use App\Services\Sessions\SessionDelayService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Scheduling Spec §12.2b, §12.3a (v9) — the time a booking is promised while the
 * session runs late, and how the session's delay is split into what moves
 * everyone (interruptions) and what only holds back the first appointment.
 *
 * Pure. Session planned 09:00, 15-minute consultations.
 */
class PromisedTimeTest extends TestCase
{
    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    private function placement(int $delayMinutes, array $claimedKeys = []): SessionPlacement
    {
        return new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(8, 3),
            $claimedKeys,
            delaySeconds: $delayMinutes * 60,
        );
    }

    private function sessionStarted(?string $startedAt, int $accumulatedSeconds): SessionVisit
    {
        return (new SessionVisit)->forceFill([
            'actual_started_at' => $startedAt === null ? null : $this->at($startedAt),
            'accumulated_delay_seconds' => $accumulatedSeconds,
        ]);
    }

    // ------------------------------------------------------ promisedTimeFor

    public function test_a_slot_claim_made_while_late_is_promised_its_delay_adjusted_slot_time(): void
    {
        $result = PlacementResult::slotClaim(PlacementRoute::ForwardSlotClaim, 3, 3000);

        $promised = (new PositionClaimService)->promisedTimeFor($this->placement(15), $result);

        $this->assertSame('09:45', $promised->format('H:i'), 'Slot 3 is 09:30 on the grid, shown 09:45 with 15 minutes of delay.');
    }

    public function test_a_slot_claim_with_no_delay_keeps_its_slot_time_derived(): void
    {
        $result = PlacementResult::slotClaim(PlacementRoute::ForwardSlotClaim, 3, 3000);

        $this->assertNull((new PositionClaimService)->promisedTimeFor($this->placement(0), $result));
    }

    public function test_placements_with_no_slot_of_their_own_are_never_promised_a_time(): void
    {
        $service = new PositionClaimService;
        $placement = $this->placement(15);

        $this->assertNull($service->promisedTimeFor($placement, PlacementResult::gapInsertion(2500)));
        $this->assertNull($service->promisedTimeFor($placement, PlacementResult::vacatedInsertionReuse(2500)));
        $this->assertNull($service->promisedTimeFor($placement, PlacementResult::slotClaim(PlacementRoute::ForwardSlotClaim, 9, 9000)), 'An extra appointment past the map has no slot basis.');
        $this->assertNull($service->promisedTimeFor($placement, PlacementResult::slotClaim(PlacementRoute::DirectedSlotClaim, 3, 3000)), 'A directed claim keeps the time typed, not a promise.');
    }

    // ------------------------------------------------- session delay split

    public function test_an_unstarted_session_has_no_interruption_delay_and_a_live_start_floor(): void
    {
        $delay = new SessionDelayService;
        $session = $this->sessionStarted(null, 0);

        $this->assertSame(0, $delay->interruptionDelaySeconds($session, $this->plannedStart));
        $this->assertSame(15 * 60, $delay->startFloorDelaySeconds($session, $this->plannedStart, $this->at('09:16')));
    }

    public function test_after_start_the_floor_is_the_frozen_start_delay_and_does_not_grow(): void
    {
        $delay = new SessionDelayService;
        // Started 09:26: frozen at the last displayed step, 25 minutes.
        $session = $this->sessionStarted('09:26', 25 * 60);

        $this->assertSame(25 * 60, $delay->startFloorDelaySeconds($session, $this->plannedStart, $this->at('09:26')));
        $this->assertSame(25 * 60, $delay->startFloorDelaySeconds($session, $this->plannedStart, $this->at('11:00')));
        $this->assertSame(0, $delay->interruptionDelaySeconds($session, $this->plannedStart), 'The start delay is not an interruption.');
    }

    public function test_only_completed_pauses_count_as_interruption_delay(): void
    {
        $delay = new SessionDelayService;
        // 25 minutes frozen at start plus a 10-minute pause.
        $session = $this->sessionStarted('09:26', (25 + 10) * 60);

        $this->assertSame(10 * 60, $delay->interruptionDelaySeconds($session, $this->plannedStart));
    }

    public function test_a_session_started_on_time_has_no_floor(): void
    {
        $delay = new SessionDelayService;
        $session = $this->sessionStarted('09:00', 0);

        $this->assertSame(0, $delay->startFloorDelaySeconds($session, $this->plannedStart, $this->at('10:00')));
    }
}

<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §8.3–§8.5 — placement routing, keys, and the gap cap.
 *
 * Pure; no database and no ambient clock. Every case fixes a session planned
 * 09:00 with 15-minute consultations, so position p sits at 09:00 + (p−1)×15.
 */
class PositionClaimServiceTest extends TestCase
{
    private PositionClaimService $service;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PositionClaimService;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    /** @param  list<int>  $claimedKeys */
    private function placement(array $claimedKeys = [], int $capacity = 8): SessionPlacement
    {
        $map = (new PlacementMapBuilder(new DistributionCalculator))->build($capacity, 3);

        return new SessionPlacement($this->plannedStart, 15, $map, $claimedKeys);
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    // ------------------------------------------ route (c), the ordinary path

    public function test_a_booking_with_no_requested_time_takes_the_first_free_position(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('08:00'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(1, $result->position);
        $this->assertSame(1000, $result->sortKey);
        $this->assertSame(1, $result->queueNumber, 'A slot claim is numbered at creation (Spec §5).');
    }

    public function test_it_skips_positions_that_are_already_claimed(): void
    {
        $result = $this->service->claim($this->placement([1000, 2000]), $this->at('08:00'));

        $this->assertSame(3, $result->position);
        $this->assertSame(3000, $result->sortKey);
    }

    /**
     * Spec §8.4 step 1 — forward-only search. Position 1 is free but its nominal
     * time has passed, and no patient is handed an Expected Time in the past.
     */
    public function test_it_never_claims_a_position_whose_time_has_passed(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('09:20'));

        $this->assertSame(3, $result->position, '09:20 falls in position 2, so the first future position is 3.');
    }

    public function test_it_refuses_when_every_position_is_claimed(): void
    {
        $allTaken = array_map(static fn (int $p): int => $p * 1000, range(1, 8));

        $result = $this->service->claim($this->placement($allTaken), $this->at('08:00'));

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::NoForwardPositionAvailable, $result->refusal);
    }

    public function test_it_refuses_when_every_remaining_position_has_elapsed(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('23:00'));

        $this->assertSame(PlacementRefusal::NoForwardPositionAvailable, $result->refusal);
    }

    // ---------------------------------------------- route (b), staff-directed

    public function test_a_requested_time_landing_on_a_free_position_claims_it(): void
    {
        // Position 4 sits at 09:45.
        $result = $this->service->claim($this->placement(), $this->at('08:00'), $this->at('09:45'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(4, $result->position);
        $this->assertSame(4000, $result->sortKey);
        $this->assertSame(4, $result->queueNumber);
    }

    /**
     * Spec §8.4 route (b) corollary: a requested time on a free but elapsed
     * position falls back to the forward search rather than publishing a past
     * Expected Time.
     */
    public function test_a_requested_time_that_has_already_passed_falls_back_to_the_forward_search(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('10:00'), $this->at('09:15'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(5, $result->position, '10:00 falls in position 5, which is the first future one.');
    }

    // ----------------------------------------------- route (a), gap insertion

    public function test_a_requested_time_on_a_claimed_position_becomes_a_gap_insertion(): void
    {
        // Position 3 sits at 09:30 and is taken, so 09:30 squeezes in after it.
        $result = $this->service->claim($this->placement([3000]), $this->at('08:00'), $this->at('09:30'));

        $this->assertSame(PlacementRoute::GapInsertion, $result->route);
        $this->assertSame(3500, $result->sortKey);
        $this->assertNull(
            $result->queueNumber,
            'Spec §8.5 step 5: an insertion has no number of its own and receives one when called.'
        );
        $this->assertNull($result->position);
    }

    /** Spec §8.2 — successive insertions subdivide the 1000-wide gap, never colliding. */
    public function test_successive_insertions_into_one_gap_keep_arrival_order(): void
    {
        $claimed = [3000];

        foreach ([3500, 3750, 3875] as $expected) {
            $result = $this->service->claim(
                $this->placement($claimed),
                $this->at('08:00'),
                $this->at('09:30'),
            );

            $this->assertSame($expected, $result->sortKey);
            $this->assertNotContains($result->sortKey, $claimed, 'A key must never collide with an existing one.');

            $claimed[] = $result->sortKey;
        }
    }

    /** Spec §8.5 — a 4th insertion between the same two neighbours fails outright. */
    public function test_a_fourth_insertion_into_the_same_gap_is_refused(): void
    {
        $result = $this->service->claim(
            $this->placement([3000, 3500, 3750, 3875]),
            $this->at('08:00'),
            $this->at('09:30'),
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::GapFull, $result->refusal);
    }

    /**
     * The cap is per gap, not per session: a full gap must not block an
     * insertion somewhere else.
     */
    public function test_a_full_gap_does_not_block_a_different_gap(): void
    {
        $result = $this->service->claim(
            $this->placement([3000, 3500, 3750, 3875, 5000]),
            $this->at('08:00'),
            $this->at('10:00'), // position 5, which is claimed
        );

        $this->assertSame(PlacementRoute::GapInsertion, $result->route);
        $this->assertSame(5500, $result->sortKey);
    }

    /** Spec §8.5 step 4 — neither neighbour is touched, and nobody is renumbered. */
    public function test_an_insertion_never_reuses_or_disturbs_an_existing_key(): void
    {
        $claimed = [1000, 2000, 3000, 4000];

        $result = $this->service->claim($this->placement($claimed), $this->at('08:00'), $this->at('09:30'));

        $this->assertGreaterThan(3000, $result->sortKey);
        $this->assertLessThan(4000, $result->sortKey);
        $this->assertNotContains($result->sortKey, $claimed);
    }

    /**
     * §9 and §15: staff may add at any time and a session may run past its
     * planned end, so a time outside the mapped positions is a hint rather than
     * an error — it falls back to the forward search.
     */
    public function test_a_requested_time_outside_the_session_falls_back_to_the_forward_search(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('08:00'), $this->at('22:00'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(1, $result->position);
    }

    /**
     * The single-writer property in aggregate: across a full session, no key is
     * ever issued twice and no claimed position is handed out again.
     */
    public function test_no_key_is_ever_issued_twice_across_a_full_session(): void
    {
        $claimed = [];

        for ($i = 0; $i < 8; $i++) {
            $result = $this->service->claim($this->placement($claimed), $this->at('08:00'));

            $this->assertTrue($result->isPlaced());
            $this->assertNotContains($result->sortKey, $claimed);

            $claimed[] = $result->sortKey;
        }

        $this->assertSame($claimed, array_unique($claimed));
        $this->assertCount(8, $claimed);

        $this->assertSame(
            PlacementRefusal::NoForwardPositionAvailable,
            $this->service->claim($this->placement($claimed), $this->at('08:00'))->refusal,
        );
    }
}

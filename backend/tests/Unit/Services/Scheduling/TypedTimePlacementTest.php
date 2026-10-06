<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\PlacementAdjustment;
use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §8.3 (v10) — a staff-typed clock time is located among the
 * appointments as they are *published*, not on the planned grid.
 *
 * Pure. Session planned 09:00, `D = 10`, twelve positions: position p sits at
 * 09:00 + (p − 1) × 10 on the grid. Each case supplies the published window of
 * every rank, so a queue running behind its grid can be described exactly.
 */
class TypedTimePlacementTest extends TestCase
{
    private PositionClaimService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PositionClaimService;
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $windows  key => [start, finish]
     * @param  list<int>  $vacated  keys no live visit holds
     */
    private function placement(array $windows, array $vacated = []): SessionPlacement
    {
        $keys = array_keys($windows);

        return new SessionPlacement(
            CarbonImmutable::parse('2026-08-25 09:00:00'),
            10,
            (new PlacementMapBuilder(new DistributionCalculator))->build(12, 3),
            $keys,
            array_values(array_diff($keys, $vacated)),
            rankStartsByKey: array_map(fn (array $w): CarbonImmutable => $this->at($w[0]), $windows),
            rankFinishesByKey: array_map(fn (array $w): CarbonImmutable => $this->at($w[1]), $windows),
        );
    }

    // ------------------------------------------------------- free time

    /** The reported case: free on the screen, so free in the queue. */
    public function test_a_free_looking_time_between_two_appointments_goes_between_them_as_typed(): void
    {
        // Slot 7 is pushed to 10:10, leaving 10:00-10:10 free after slot 6.
        $placement = $this->placement([6000 => ['09:50', '10:00'], 7000 => ['10:10', '10:20']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('10:00'));

        $this->assertSame(PlacementRoute::GapInsertion, $result->route);
        $this->assertSame(6500, $result->sortKey, 'Between 6 and 7 — the grid would have put it after 7.');
        $this->assertNull($this->service->overlapAdjustment($placement, $result, $this->at('10:00')));
        $this->assertSame('10:00', $this->service->shownTimeFor($placement, $result, $this->at('10:00'))->format('H:i'));
    }

    public function test_an_unclaimed_position_between_the_neighbours_is_used_before_any_insertion(): void
    {
        $placement = $this->placement([5000 => ['09:40', '09:50'], 8000 => ['10:10', '10:20']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('10:02'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(7, $result->position, 'Position 7 (10:00-10:10) holds 10:02.');
        $this->assertSame(7, $result->queueNumber, 'It takes the position\'s number.');
    }

    public function test_with_several_unclaimed_positions_the_one_holding_the_time_wins_else_the_nearest(): void
    {
        $placement = $this->placement([5000 => ['09:40', '09:50'], 9000 => ['10:30', '10:40']]);

        $this->assertSame(6, $this->service->claim($placement, $this->at('09:00'), $this->at('09:55'))->position);
        $this->assertSame(7, $this->service->claim($placement, $this->at('09:00'), $this->at('10:05'))->position);
        // 10:25 is held by no unclaimed position (8 is 10:10-10:20): the nearest is 8.
        $this->assertSame(8, $this->service->claim($placement, $this->at('09:00'), $this->at('10:25'))->position);
    }

    public function test_a_time_before_the_first_appointment_goes_before_it(): void
    {
        $placement = $this->placement([1000 => ['09:20', '09:30']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:10'));

        $this->assertSame(PlacementRoute::GapInsertion, $result->route);
        $this->assertSame(500, $result->sortKey, 'In front of position 1 — there is no earlier position to take.');
    }

    // ---------------------------------------------------- inside an appointment

    public function test_a_time_inside_an_appointment_goes_right_after_it_and_says_so(): void
    {
        $placement = $this->placement([6000 => ['09:50', '10:00'], 7000 => ['10:00', '10:10']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:55'));

        $this->assertSame(6500, $result->sortKey, 'After the one holding the time, never in front of it.');
        $this->assertSame(
            PlacementAdjustment::PlacedAfterOverlap,
            $this->service->overlapAdjustment($placement, $result, $this->at('09:55')),
        );
        $this->assertSame('10:00', $this->service->shownTimeFor($placement, $result, $this->at('09:55'))->format('H:i'));
    }

    public function test_a_time_inside_an_appointment_claims_a_free_position_after_it_when_one_follows(): void
    {
        $placement = $this->placement([6000 => ['09:50', '10:00']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:55'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(7, $result->position, 'The nearest unclaimed position after it.');
    }

    public function test_a_time_exactly_at_a_finish_is_free_and_exactly_at_a_start_is_inside(): void
    {
        $placement = $this->placement([6000 => ['09:50', '10:00'], 7000 => ['10:10', '10:20']]);

        $this->assertSame(6000, $placement->locate($this->at('10:00'))->placeAfter(), 'Free time: right after the rank before it.');
        $this->assertSame(7000, $placement->locate($this->at('10:10'))->placeAfter(), 'Inside 7: right after 7.');
    }

    // ------------------------------------------------- queued insertions

    public function test_a_second_walk_in_typed_for_the_same_time_keeps_arrival_order(): void
    {
        $placement = $this->placement([
            3000 => ['09:20', '09:30'],
            3500 => ['09:30', '09:40'],
            4000 => ['09:40', '09:50'],
        ]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:25'));

        $this->assertSame(3750, $result->sortKey, 'Behind the walk-in already queued, in front of position 4.');
    }

    public function test_a_numbered_appointment_behind_is_pushed_not_skipped(): void
    {
        $placement = $this->placement([3000 => ['09:20', '09:30'], 4000 => ['09:30', '09:40']]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:25'));

        $this->assertSame(3500, $result->sortKey);
    }

    public function test_the_fourth_insertion_into_a_gap_is_refused(): void
    {
        $placement = $this->placement([
            3000 => ['09:20', '09:30'],
            3500 => ['09:30', '09:40'],
            3750 => ['09:40', '09:50'],
            3875 => ['09:50', '10:00'],
            4000 => ['10:00', '10:10'],
        ]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:25'));

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::GapFull, $result->refusal);
    }

    // ---------------------------------------------------- vacated places

    public function test_a_time_inside_a_vacated_place_takes_it_and_its_number(): void
    {
        $placement = $this->placement([6000 => ['09:50', '10:00'], 7000 => ['10:00', '10:10']], vacated: [6000]);

        $result = $this->service->claim($placement, $this->at('09:00'), $this->at('09:55'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(6000, $result->sortKey);
        $this->assertSame(6, $result->queueNumber);
        $this->assertNull($this->service->overlapAdjustment($placement, $result, $this->at('09:55')), 'Nobody is pushed.');
    }

    public function test_a_vacated_insertion_is_taken_by_staff_but_never_given_to_a_postponed_patient(): void
    {
        $placement = $this->placement([
            6000 => ['09:50', '10:00'],
            6500 => ['10:00', '10:10'],
            7000 => ['10:10', '10:20'],
        ], vacated: [6500]);

        $staff = $this->service->claim($placement, $this->at('09:00'), $this->at('10:05'), mayReuseVacatedInsertion: true);
        $this->assertSame(PlacementRoute::VacatedInsertionReuse, $staff->route);
        $this->assertSame(6500, $staff->sortKey);
        $this->assertNull($staff->queueNumber);

        $postponed = $this->service->claim($placement, $this->at('09:00'), $this->at('10:05'));
        $this->assertNotSame(PlacementRoute::VacatedInsertionReuse, $postponed->route, 'A postponed patient always receives a number.');
        $this->assertNotSame(6500, $postponed->sortKey);
    }

    // ----------------------------------------------------- outside the duty

    public function test_a_time_after_the_last_position_falls_back_to_the_forward_search_and_says_so(): void
    {
        $placement = $this->placement([1000 => ['09:00', '09:10']]);

        $result = $this->service->claim($placement, $this->at('08:00'), $this->at('15:00'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame([PlacementAdjustment::MovedToNextAvailable], $result->adjustments);
    }

    public function test_the_duty_ends_where_the_last_position_or_the_last_pushed_appointment_does(): void
    {
        $this->assertSame('11:00', $this->placement([1000 => ['09:00', '09:10']])->endsAt()->format('H:i'));
        $this->assertSame('12:30', $this->placement([12000 => ['12:20', '12:30']])->endsAt()->format('H:i'));
    }

    public function test_a_typed_placement_is_never_published_earlier_than_typed(): void
    {
        $placement = $this->placement([6000 => ['09:50', '10:00']]);

        $this->assertSame('10:00', $placement->projectedStartAt(6500, $this->at('09:55'))->format('H:i'));
        $this->assertSame('10:20', $placement->projectedStartAt(6500, $this->at('10:20'))->format('H:i'));
    }
}

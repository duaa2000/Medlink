<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\BookingChannel;
use App\Enums\PlacementRoute;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec v8 §8.3.2 — where a booking with no requested time lands when
 * cancelled, no-show or postponed-away appointments have left places behind.
 *
 * Pure. Session planned 09:00, 15-minute consultations, capacity 8 (Advance
 * positions {3, 6, 8}), so position p sits at 09:00 + (p − 1) × 15.
 */
class VacatedPlacePlacementTest extends TestCase
{
    private PositionClaimService $service;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PositionClaimService;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    /**
     * @param  list<int>  $claimedKeys  every key ever issued
     * @param  list<int>  $liveKeys  keys a live visit still holds
     * @param  array<int, CarbonImmutable>  $rankStarts  cascaded start per key
     * @param  list<int>  $takenNumbers
     */
    private function placement(array $claimedKeys, array $liveKeys, array $rankStarts = [], array $takenNumbers = []): SessionPlacement
    {
        return new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(8, 3),
            $claimedKeys,
            $liveKeys,
            rankStartsByKey: $rankStarts,
            takenQueueNumbers: $takenNumbers,
        );
    }

    public function test_a_vacated_position_is_taken_before_a_later_free_one_and_gives_its_number_back(): void
    {
        $result = $this->service->claim($this->placement([1000, 2000], [1000]), $this->at('08:00'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(2, $result->position);
        $this->assertSame(2000, $result->sortKey);
        $this->assertSame(2, $result->queueNumber, 'The place\'s own number goes to its next occupant.');
    }

    public function test_the_earliest_available_place_wins_whether_vacated_or_never_claimed(): void
    {
        // Position 1 never claimed, position 2 vacated: the earlier one wins.
        $result = $this->service->claim($this->placement([2000], []), $this->at('08:00'));

        $this->assertSame(1, $result->position);
    }

    /**
     * A running-late queue: position 2's grid time (09:15) is long gone at
     * 10:00, but the time it would publish is 10:30. It is still ahead, so it
     * is taken — the undelayed grid must not rule it out.
     */
    public function test_a_vacated_place_is_judged_by_the_time_it_would_publish_not_the_grid(): void
    {
        $placement = $this->placement([1000, 2000], [1000], [2000 => $this->at('10:30')]);

        $result = $this->service->claim($placement, $this->at('10:00'));

        $this->assertSame(2, $result->position);
        $this->assertSame(2000, $result->sortKey);
    }

    public function test_a_vacated_place_whose_published_time_has_gone_is_skipped(): void
    {
        // Position 2 would publish 09:50, which is behind 10:00. Position 3 is
        // the first never-claimed position whose grid time (09:30) is also gone,
        // so the search runs on to position 5 (10:00).
        $placement = $this->placement([1000, 2000], [1000], [2000 => $this->at('09:50')]);

        $result = $this->service->claim($placement, $this->at('10:00'));

        $this->assertNotSame(2, $result->position);
        $this->assertSame(5, $result->position);
    }

    public function test_a_place_whose_number_is_already_held_is_never_reissued(): void
    {
        // A session that pre-dates v8 can hold a live row with number 2 elsewhere.
        $placement = $this->placement([1000, 2000], [1000], takenNumbers: [1, 2]);

        $result = $this->service->claim($placement, $this->at('08:00'));

        $this->assertSame(3, $result->position);
    }

    // ------------------------------------- unclaimed slots, delay-adjusted (v8.1)

    public function test_an_unclaimed_slot_is_judged_by_its_delay_adjusted_published_time(): void
    {
        // 15 minutes of delay: slots are shown at 09:15, 09:30, 09:45 …
        $placement = new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(8, 3),
            delaySeconds: 15 * 60,
        );

        // At 09:20 slot 1 (shown 09:15) is behind us; slot 2 (shown 09:30, grid
        // 09:15) is still ahead and is the first available.
        $result = $this->service->claim($placement, $this->at('09:20'));

        $this->assertSame(2, $result->position);
    }

    public function test_an_unclaimed_slot_whose_published_time_has_passed_is_still_skipped(): void
    {
        $placement = new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(8, 3),
            delaySeconds: 15 * 60,
        );

        // 09:31 is past slot 2's published 09:30, so slot 3 (09:45) is next.
        $this->assertSame(3, $this->service->claim($placement, $this->at('09:31'))->position);
    }

    // ------------------------------------------------ vacated insertions

    public function test_a_staff_booking_takes_a_vacated_insertion_and_stays_unnumbered(): void
    {
        // Positions 1 and 2 are live; the insertion after 2 (key 2500) was cancelled.
        $placement = $this->placement([1000, 2000, 2500], [1000, 2000]);

        $result = $this->service->claim(
            $placement,
            $this->at('08:00'),
            mayReuseVacatedInsertion: true,
        );

        $this->assertSame(PlacementRoute::VacatedInsertionReuse, $result->route);
        $this->assertSame(2500, $result->sortKey);
        $this->assertNull($result->queueNumber, 'An insertion has no number of its own (§8.5 step 5).');
        $this->assertNull($result->position);
    }

    public function test_a_patient_never_takes_a_vacated_insertion(): void
    {
        $placement = $this->placement([1000, 2000, 2500], [1000, 2000]);

        $result = $this->service->claim($placement, $this->at('08:00'));

        $this->assertSame(3, $result->position, 'A patient is never left without a number.');
        $this->assertNotNull($result->queueNumber);
    }

    public function test_an_advance_booking_does_not_take_an_unlabelled_insertion(): void
    {
        $placement = $this->placement([1000, 2000, 2500], [1000, 2000]);

        $result = $this->service->claim(
            $placement,
            $this->at('08:00'),
            channel: BookingChannel::Advance,
            mayReuseVacatedInsertion: true,
        );

        $this->assertSame(3, $result->position, 'Advance may take only Advance-labelled places (§8.4).');
    }

    public function test_a_vacated_insertion_whose_published_time_has_gone_is_skipped(): void
    {
        $placement = $this->placement([1000, 2000, 2500], [1000, 2000], [2500 => $this->at('08:30')]);

        $result = $this->service->claim(
            $placement,
            $this->at('09:00'),
            mayReuseVacatedInsertion: true,
        );

        $this->assertNotSame(PlacementRoute::VacatedInsertionReuse, $result->route);
    }

    public function test_a_live_insertion_is_never_reused(): void
    {
        $placement = $this->placement([1000, 2000, 2500], [1000, 2000, 2500]);

        $result = $this->service->claim(
            $placement,
            $this->at('08:00'),
            mayReuseVacatedInsertion: true,
        );

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(3, $result->position);
    }

    public function test_reusing_a_vacated_insertion_creates_no_key_so_the_gap_cap_is_untouched(): void
    {
        // Three insertions ever placed after position 2, all cancelled: the gap
        // is "full" for a new directed insertion (§8.5), yet a no-time staff
        // booking may still take one of the places.
        $claimed = [1000, 2000, 2500, 2750, 2875];
        $placement = $this->placement($claimed, [1000, 2000]);

        $reuse = $this->service->claim($placement, $this->at('08:00'), mayReuseVacatedInsertion: true);
        $this->assertSame(2500, $reuse->sortKey);

        $directed = $this->service->claim($placement, $this->at('08:00'), $this->at('09:20'));
        $this->assertFalse($directed->isPlaced(), 'A 4th insertion into the same gap is still refused.');
    }

    // --------------------------------------------- extra appointments

    public function test_a_staff_append_reuses_a_vacated_extra_position_first(): void
    {
        $all = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 9000, 10000];
        $live = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 10000];

        $result = $this->service->claim(
            $this->placement($all, $live),
            $this->at('08:00'),
            mayExtendBeyondMap: true,
        );

        $this->assertSame(9, $result->position);
        $this->assertSame(9000, $result->sortKey);
        $this->assertSame(9, $result->queueNumber);
    }

    public function test_a_patient_never_takes_a_vacated_extra_position(): void
    {
        $all = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 9000];
        $live = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];

        $result = $this->service->claim($this->placement($all, $live), $this->at('08:00'));

        $this->assertFalse($result->isPlaced());
    }

    public function test_an_extra_position_whose_number_is_held_is_not_reissued(): void
    {
        $all = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 9000];
        $live = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];

        $result = $this->service->claim(
            $this->placement($all, $live, takenNumbers: [9]),
            $this->at('08:00'),
            mayExtendBeyondMap: true,
        );

        $this->assertSame(10, $result->position, 'Falls through to a new extra position rather than collide.');
    }
}

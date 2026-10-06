<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\BookingChannel;
use App\Enums\PlacementAdjustment;
use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PlacementResult;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec v12 §8.4 — the catalogue of places a booking may take, and the
 * claim of one the employee chose from it.
 *
 * Pure. Session planned 09:00, 15-minute consultations, capacity 8 with Advance
 * quota 3, so the map labels positions {3, 6, 8} Advance and position `p` sits
 * at 09:00 + (p − 1) × 15.
 */
class AvailablePlacesTest extends TestCase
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
     * @param  list<int>  $takenNumbers
     */
    private function placement(array $claimedKeys = [], array $liveKeys = [], array $takenNumbers = [], int $delaySeconds = 0): SessionPlacement
    {
        return new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(8, 3),
            $claimedKeys,
            $liveKeys,
            delaySeconds: $delaySeconds,
            takenQueueNumbers: $takenNumbers,
        );
    }

    /**
     * @param  list<PlacementResult>  $places
     * @return list<int>
     */
    private function keys(array $places): array
    {
        return array_map(static fn (PlacementResult $place): int => (int) $place->sortKey, $places);
    }

    private function available(SessionPlacement $placement, string $now, BookingChannel $channel = BookingChannel::Daily, bool $mayReuseInsertion = false): array
    {
        return $this->service->availablePlaces($placement, $this->at($now), $channel, false, $mayReuseInsertion);
    }

    // ------------------------------------------------------- the catalogue

    public function test_every_unclaimed_position_is_available_to_a_daily_booking_in_queue_order(): void
    {
        $this->assertSame(
            [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000],
            $this->keys($this->available($this->placement(), '08:00')),
        );
    }

    public function test_a_vacated_position_sits_among_the_unclaimed_ones_in_queue_order(): void
    {
        $placement = $this->placement([1000, 2000, 3000], [1000, 3000]);

        $this->assertSame(
            [2000, 4000, 5000, 6000, 7000, 8000],
            $this->keys($this->available($placement, '08:00')),
        );
    }

    public function test_an_advance_booking_is_offered_only_the_advance_labelled_positions(): void
    {
        $this->assertSame(
            [3000, 6000, 8000],
            $this->keys($this->available($this->placement(), '08:00', BookingChannel::Advance)),
        );
    }

    public function test_an_elapsed_unclaimed_position_is_not_available(): void
    {
        // 09:40: positions 1-3 (09:00, 09:15, 09:30) are behind us.
        $this->assertSame(
            [4000, 5000, 6000, 7000, 8000],
            $this->keys($this->available($this->placement(), '09:40')),
        );
    }

    public function test_an_unclaimed_position_is_judged_by_its_delay_adjusted_time(): void
    {
        // 15 minutes late: slot 1 is shown at 09:15 — behind 09:20; slot 2 at 09:30 is ahead.
        $placement = $this->placement(delaySeconds: 15 * 60);

        $this->assertSame(2000, $this->keys($this->available($placement, '09:20'))[0]);
    }

    public function test_a_position_whose_number_is_already_held_is_not_available(): void
    {
        $placement = $this->placement([2000], [], takenNumbers: [2]);

        $this->assertNotContains(2000, $this->keys($this->available($placement, '08:00')));
    }

    public function test_a_vacated_insertion_place_is_offered_only_when_it_may_be_reused(): void
    {
        // 1500 was an insertion between positions 1 and 2; it is vacated.
        $placement = $this->placement([1000, 1500, 2000], [1000, 2000]);

        $this->assertNotContains(1500, $this->keys($this->available($placement, '08:00')));
        $this->assertSame(
            [1500, 3000],
            array_slice($this->keys($this->available($placement, '08:00', mayReuseInsertion: true)), 0, 2),
        );
    }

    public function test_the_first_available_place_is_exactly_what_the_forward_search_takes(): void
    {
        $fixtures = [
            [$this->placement(), '08:00', BookingChannel::Daily],
            [$this->placement([1000, 2000], [1000]), '08:00', BookingChannel::Daily],
            [$this->placement([1000, 2000, 3000], [1000, 3000]), '09:20', BookingChannel::Daily],
            [$this->placement(), '08:00', BookingChannel::Advance],
            [$this->placement([3000, 6000], [3000]), '08:00', BookingChannel::Advance],
        ];

        foreach ($fixtures as [$placement, $now, $channel]) {
            $forward = $this->service->claim($placement, $this->at($now), channel: $channel);

            $this->assertSame(
                $forward->sortKey,
                $this->available($placement, $now, $channel)[0]->sortKey,
                'The catalogue and the automatic search must agree on the first place.',
            );
        }
    }

    // ---------------------------------------------------- places past the map

    public function test_offered_places_add_the_extra_appointment_a_staff_booking_may_open(): void
    {
        $everyPositionClaimed = $this->placement(range(1000, 8000, 1000), range(1000, 8000, 1000));

        $this->assertSame([], $this->available($everyPositionClaimed, '08:00'));
        $this->assertSame(
            [9000],
            $this->keys($this->service->offeredPlaces($everyPositionClaimed, $this->at('08:00'), BookingChannel::Daily, true, false)),
        );
    }

    public function test_a_patient_is_never_offered_an_extra_appointment(): void
    {
        $everyPositionClaimed = $this->placement(range(1000, 8000, 1000), range(1000, 8000, 1000));

        $this->assertSame(
            [],
            $this->service->offeredPlaces($everyPositionClaimed, $this->at('08:00'), BookingChannel::Daily, false, false),
        );
    }

    public function test_a_vacated_extra_position_is_offered_before_a_new_one(): void
    {
        $claimed = [...range(1000, 8000, 1000), 9000];
        $live = range(1000, 8000, 1000);

        $this->assertSame(
            [9000, 10000],
            $this->keys($this->service->offeredPlaces($this->placement($claimed, $live), $this->at('08:00'), BookingChannel::Daily, true, false)),
        );
    }

    // ----------------------------------------------------- the chosen place

    public function test_a_chosen_unclaimed_position_is_claimed_with_its_own_key_and_number(): void
    {
        $result = $this->service->claimChosenPlace($this->placement(), $this->at('08:00'), 5000, BookingChannel::Daily, true, false);

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(5, $result->position);
        $this->assertSame(5000, $result->sortKey);
        $this->assertSame(5, $result->queueNumber);
        $this->assertSame([], $result->adjustments);
    }

    public function test_a_chosen_vacated_position_hands_over_its_own_number(): void
    {
        $result = $this->service->claimChosenPlace(
            $this->placement([1000, 2000], [1000]),
            $this->at('08:00'),
            2000,
            BookingChannel::Daily,
            true,
            false,
        );

        $this->assertSame(2000, $result->sortKey);
        $this->assertSame(2, $result->queueNumber);
    }

    public function test_a_chosen_vacated_insertion_place_stays_unnumbered_and_is_for_staff_that_may_leave_it_so(): void
    {
        $placement = $this->placement([1000, 1500, 2000], [1000, 2000]);

        $result = $this->service->claimChosenPlace($placement, $this->at('08:00'), 1500, BookingChannel::Daily, true, true);

        $this->assertSame(PlacementRoute::VacatedInsertionReuse, $result->route);
        $this->assertNull($result->queueNumber);

        $refused = $this->service->claimChosenPlace($placement, $this->at('08:00'), 1500, BookingChannel::Daily, true, false);

        $this->assertSame(PlacementRefusal::ChosenPlaceUnavailable, $refused->refusal);
    }

    public function test_a_chosen_extra_appointment_carries_the_extra_appointment_confirmation(): void
    {
        $everyPositionClaimed = $this->placement(range(1000, 8000, 1000), range(1000, 8000, 1000));

        $result = $this->service->claimChosenPlace($everyPositionClaimed, $this->at('08:00'), 9000, BookingChannel::Daily, true, false);

        $this->assertTrue($result->isPlaced());
        $this->assertSame(9, $result->queueNumber);
        $this->assertSame([PlacementAdjustment::ExtraAppointmentOnDuty], $result->adjustments);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function unavailableKeys(): iterable
    {
        yield 'a place a live visit holds' => [1000, '08:00'];
        yield 'a place whose time has passed' => [2000, '09:20'];
        yield 'a key that is not a place at all' => [1234, '08:00'];
        yield 'a key past every position' => [99000, '08:00'];
        yield 'zero' => [0, '08:00'];
    }

    #[DataProvider('unavailableKeys')]
    public function test_a_chosen_place_that_is_not_offered_is_refused(int $key, string $now): void
    {
        $result = $this->service->claimChosenPlace($this->placement([1000], [1000]), $this->at($now), $key, BookingChannel::Daily, false, false);

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::ChosenPlaceUnavailable, $result->refusal);
    }

    public function test_a_chosen_place_the_booking_channel_may_not_take_is_refused(): void
    {
        // Position 4 is Daily-labelled; an Advance booking is not offered it.
        $result = $this->service->claimChosenPlace($this->placement(), $this->at('08:00'), 4000, BookingChannel::Advance, false, false);

        $this->assertSame(PlacementRefusal::ChosenPlaceUnavailable, $result->refusal);
    }

    public function test_an_extra_appointment_is_refused_to_a_booking_that_may_not_extend_the_map(): void
    {
        $everyPositionClaimed = $this->placement(range(1000, 8000, 1000), range(1000, 8000, 1000));

        $result = $this->service->claimChosenPlace($everyPositionClaimed, $this->at('08:00'), 9000, BookingChannel::Daily, false, false);

        $this->assertSame(PlacementRefusal::ChosenPlaceUnavailable, $result->refusal);
    }
}

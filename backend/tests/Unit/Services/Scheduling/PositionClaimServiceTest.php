<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\BookingChannel;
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

    /**
     * @param  list<int>  $claimedKeys  every key ever issued, live or vacated
     * @param  list<int>  $liveClaimedKeys  keys still held by a live visit
     */
    private function placementWithVacancy(array $claimedKeys, array $liveClaimedKeys, int $capacity = 12): SessionPlacement
    {
        $map = (new PlacementMapBuilder(new DistributionCalculator))->build($capacity, 3);

        return new SessionPlacement($this->plannedStart, 15, $map, $claimedKeys, $liveClaimedKeys);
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
     * Spec §8.4, D2 correction: a directed claim is placed at the time asked
     * for. It is not rounded to a slot start, and nothing about it is flagged
     * as an adjustment.
     */
    public function test_a_directed_claim_carries_no_adjustment(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('08:00'), $this->at('09:50'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(4, $result->position, '09:50 lies in position 4 (09:45–10:00).');
        $this->assertSame([], $result->adjustments);
    }

    /**
     * Spec §8.4, D1: a typed time is mapped onto the delay-adjusted timeline,
     * so in a session running an hour late, 10:35 lands on the position whose
     * *published* time contains it — not on the planned-grid position at 10:30.
     */
    public function test_a_typed_time_is_mapped_onto_the_delay_adjusted_timeline(): void
    {
        $map = (new PlacementMapBuilder(new DistributionCalculator))->build(12, 3);
        $delayed = new SessionPlacement($this->plannedStart, 15, $map, [], null, 0, 3600);

        $result = $this->service->claim($delayed, $this->at('08:00'), $this->at('10:35'));

        // Effective grid starts 10:00: 10:35 is 35 minutes in, so position 3.
        $this->assertSame(3, $result->position);
        $this->assertSame('10:30', $delayed->effectiveTimeFor(3)->format('H:i'));
        $this->assertSame('09:30', $delayed->nominalTimeFor(3)->format('H:i'));
    }

    public function test_the_planned_and_effective_timelines_are_identical_without_delay(): void
    {
        $placement = $this->placement();

        $this->assertSame(
            $placement->nominalTimeFor(5)->getTimestamp(),
            $placement->effectiveTimeFor(5)->getTimestamp(),
        );
    }

    /**
     * Spec §8.4, Inv. 1: a typed time past the last position yields no
     * position, so staff are placed as an extra appointment — and that
     * substitution is recorded for the caller to confirm, never silent.
     */
    public function test_a_typed_time_beyond_the_map_takes_the_next_position_and_says_so(): void
    {
        // 8 positions end at 11:00; 14:00 is beyond them.
        $result = $this->service->claim(
            $this->placement(),
            $this->at('08:00'),
            $this->at('14:00'),
            mayExtendBeyondMap: true,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(1, $result->position);
        $this->assertSame([PlacementAdjustment::MovedToNextAvailable], $result->adjustments);
    }

    public function test_a_typed_time_beyond_a_full_map_is_an_extra_appointment_and_says_so(): void
    {
        $result = $this->service->claim(
            $this->placement([1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000]),
            $this->at('08:00'),
            $this->at('14:00'),
            mayExtendBeyondMap: true,
        );

        $this->assertSame(9, $result->position);
        $this->assertSame([PlacementAdjustment::ExtraAppointmentOnDuty], $result->adjustments);
    }

    public function test_a_typed_time_before_the_duty_starts_falls_back_to_the_forward_search(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('07:00'), $this->at('08:30'));

        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame([PlacementAdjustment::MovedToNextAvailable], $result->adjustments);
    }

    // ------------------------------------------- Advance window (Spec §7.7)

    /** 12 positions at 15 minutes: 09:00 … 11:45. A planned end of 10:00 leaves four inside. */
    private function placementEndingAt(string $plannedEnd): SessionPlacement
    {
        $map = (new PlacementMapBuilder(new DistributionCalculator))->build(12, 12);

        return new SessionPlacement($this->plannedStart, 15, $map, [], null, 0, 0, $this->at($plannedEnd));
    }

    public function test_a_patient_advance_booking_never_takes_a_position_starting_after_the_planned_end(): void
    {
        // Positions 1-4 are inside [09:00, 10:00); claim them all.
        $placement = new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(12, 12),
            [1000, 2000, 3000, 4000],
            null,
            0,
            0,
            $this->at('10:00'),
        );

        $result = $this->service->claim(
            $placement,
            $this->at('08:00'),
            channel: BookingChannel::Advance,
            enforceAdvanceWindow: true,
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::NoForwardPositionAvailable, $result->refusal);
    }

    public function test_the_last_advance_appointment_may_start_inside_and_run_past_the_planned_end(): void
    {
        // 09:45 starts before 10:00 and ends at 10:00 exactly; 09:50 would run past it.
        $placement = $this->placementEndingAt('09:50');

        $this->assertTrue($placement->startsInsidePlannedWindow(4), '09:45 starts before the planned end.');
        $this->assertFalse($placement->startsInsidePlannedWindow(5), '10:00 starts after the planned end.');
    }

    public function test_a_patient_daily_booking_is_not_limited_by_the_planned_window(): void
    {
        $placement = $this->placementEndingAt('09:30');

        $result = $this->service->claim(
            $placement,
            $this->at('09:40'),
            channel: BookingChannel::Daily,
            enforceAdvanceWindow: true,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(4, $result->position, 'Daily takes the next free position (09:45) even though it starts after 09:30.');
    }

    public function test_staff_advance_booking_past_the_planned_end_is_flagged_not_refused(): void
    {
        $placement = $this->placementEndingAt('09:30');

        $result = $this->service->claim($placement, $this->at('09:40'), channel: BookingChannel::Advance);

        $this->assertTrue($result->isPlaced());
        $this->assertSame(
            PlacementAdjustment::OutsideAdvanceWindow,
            $this->service->windowAdjustment($placement, $result, BookingChannel::Advance, null),
        );
        $this->assertNull($this->service->windowAdjustment($placement, $result, BookingChannel::Daily, null));
    }

    public function test_a_gap_insertion_is_judged_against_the_planned_end_by_its_typed_time(): void
    {
        $placement = new SessionPlacement(
            $this->plannedStart,
            15,
            (new PlacementMapBuilder(new DistributionCalculator))->build(12, 12),
            [3000, 4000],
            null,
            0,
            0,
            $this->at('10:00'),
        );

        $result = $this->service->claim($placement, $this->at('08:00'), $this->at('09:30'));

        $this->assertSame(PlacementRoute::GapInsertion, $result->route);
        $this->assertNull($this->service->windowAdjustment($placement, $result, BookingChannel::Advance, $this->at('09:30')));
        $this->assertSame(
            PlacementAdjustment::OutsideAdvanceWindow,
            $this->service->windowAdjustment($placement, $result, BookingChannel::Advance, $this->at('10:00')),
        );
    }

    // ----------------------------------------------- route (a), gap insertion

    public function test_a_requested_time_on_a_claimed_position_becomes_a_gap_insertion(): void
    {
        // 09:30 falls inside position 3's window and position 4 follows it, so
        // 09:30 squeezes in between them.
        $result = $this->service->claim($this->placement([3000, 4000]), $this->at('08:00'), $this->at('09:30'));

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
        $claimed = [3000, 4000];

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
            $this->placement([3000, 3500, 3750, 3875, 4000]),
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
            $this->placement([3000, 3500, 3750, 3875, 4000, 5000, 6000]),
            $this->at('08:00'),
            $this->at('10:50'), // inside position 5's window (10:45-11:00)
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

    // ------------------------------------------- §8.3.1, append beyond the map

    public function test_staff_may_append_past_the_last_position_when_every_slot_is_claimed(): void
    {
        $claimed = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];

        $result = $this->service->claim(
            $this->placement($claimed),
            $this->at('08:00'),
            mayExtendBeyondMap: true,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(9, $result->position, 'Appended after the last position, never between two.');
        $this->assertSame(9000, $result->sortKey, 'A canonical key, not a synthetic one (§8.2).');
        $this->assertSame(9, $result->queueNumber, 'Numbered immediately — not §8.5\'s unnumbered case.');
    }

    /**
     * The late walk-in of §9: positions remain unclaimed but every one of them
     * has already elapsed, so the forward search rightly finds nothing.
     */
    public function test_staff_may_append_when_every_remaining_position_has_elapsed(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('23:00'), mayExtendBeyondMap: true);

        $this->assertTrue($result->isPlaced());
        $this->assertSame(9, $result->position);
        $this->assertSame(9000, $result->sortKey);
    }

    public function test_a_patient_is_refused_rather_than_appended(): void
    {
        $claimed = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];

        $result = $this->service->claim($this->placement($claimed), $this->at('08:00'));

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::NoForwardPositionAvailable, $result->refusal);
    }

    /**
     * Successive appends must not collide. The second reads the first's key back
     * as claimed and goes after it, which is what keeps §8.3.1 usable more than
     * once in a session.
     */
    public function test_successive_appends_each_take_the_next_position(): void
    {
        $claimed = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];

        $first = $this->service->claim($this->placement($claimed), $this->at('08:00'), mayExtendBeyondMap: true);
        $claimed[] = $first->sortKey;

        $second = $this->service->claim($this->placement($claimed), $this->at('08:00'), mayExtendBeyondMap: true);

        $this->assertSame(10, $second->position);
        $this->assertSame(10000, $second->sortKey);
        $this->assertNotSame($first->sortKey, $second->sortKey);
    }

    /**
     * An append must not disturb what is already placed — §8.3.1's "moves
     * nobody", which is also what keeps §13 true here without a separate check.
     */
    public function test_appending_leaves_every_claimed_key_untouched(): void
    {
        $claimed = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000];
        $placement = $this->placement($claimed);

        $result = $this->service->claim($placement, $this->at('08:00'), mayExtendBeyondMap: true);

        $this->assertSame($claimed, $placement->claimedKeys);
        $this->assertNotContains($result->sortKey, $claimed);
    }

    /**
     * A gap insertion that has already used the whole gap must stay refused.
     * Appending is the answer to an exhausted *map*, never a way around §8.5's
     * 3-per-gap cap — those are different situations with different rules.
     */
    public function test_a_full_gap_is_still_refused_even_when_appending_is_permitted(): void
    {
        $claimed = [1000, 2000, 1500, 1750, 1875];

        $result = $this->service->claim(
            $this->placement($claimed),
            $this->at('08:00'),
            $this->at('09:05'),
            mayExtendBeyondMap: true,
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::GapFull, $result->refusal);
    }

    // --------------------------- the placement map's labels (§6.3.2, §8.4)

    /**
     * The helper builds `distribute(3, 5)` — the specification's own certified
     * reference vector in §6.3.1, whose Advance positions are {3, 6, 8}.
     *
     * An Advance booking with no requested time must therefore take position 3,
     * not position 1. Taking position 1 is what "Advance clusters at the start"
     * means, and invariant 11 forbids it.
     */
    public function test_an_advance_booking_skips_daily_labelled_positions(): void
    {
        $result = $this->service->claim(
            $this->placement(),
            $this->at('08:00'),
            channel: BookingChannel::Advance,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(3, $result->position);
        $this->assertSame(3000, $result->sortKey);
    }

    /** Successive Advance bookings walk the Advance-labelled positions in order. */
    public function test_advance_bookings_spread_across_the_session(): void
    {
        $claimed = [];

        foreach ([3, 6, 8] as $expected) {
            $result = $this->service->claim(
                $this->placement($claimed),
                $this->at('08:00'),
                channel: BookingChannel::Advance,
            );

            $this->assertSame($expected, $result->position);
            $claimed[] = $result->sortKey;
        }

        $this->assertSame([3000, 6000, 8000], $claimed);
    }

    /**
     * §8.3, "Available slot": unused Advance allocation flows to Daily, so a
     * Daily claim takes an unfilled Advance-labelled slot exactly as it would a
     * Daily-labelled one. This is what reproduces `Daily Capacity = C − A`.
     */
    public function test_a_daily_booking_may_take_any_unclaimed_position(): void
    {
        $result = $this->service->claim(
            $this->placement(),
            $this->at('08:00'),
            channel: BookingChannel::Daily,
        );

        $this->assertSame(1, $result->position);
    }

    /**
     * §8.4 attaches the label condition to route (c) only. A staff-directed
     * time names a specific slot, and §9 guarantees staff may place a patient
     * at any time — so a Daily-labelled position is taken as asked.
     */
    public function test_a_staff_directed_time_ignores_the_label(): void
    {
        // 09:00 + 0 x 15min = position 1, which this map labels Daily.
        $result = $this->service->claim(
            $this->placement(),
            $this->at('08:00'),
            $this->at('09:00'),
            channel: BookingChannel::Advance,
        );

        $this->assertSame(1, $result->position);
        $this->assertSame(1000, $result->sortKey);
    }

    /**
     * With every Advance-labelled position taken, the forward search has
     * nothing to give. Staff overflow past the map (§8.3.1); a patient is
     * refused, since Advance is bounded by the quota and the quota is spent.
     */
    public function test_advance_is_refused_once_every_advance_position_is_claimed(): void
    {
        $result = $this->service->claim(
            $this->placement([3000, 6000, 8000]),
            $this->at('08:00'),
            channel: BookingChannel::Advance,
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::NoForwardPositionAvailable, $result->refusal);
    }

    // ------------------------------ diagnostic: Anomaly 1 (vacated mid-queue position)

    /**
     * Diagnostic reproduction for the reported anomaly: positions 1-9 and 11
     * are live, position 10 was cancelled while its nominal time (11:15) is
     * still ahead of "now" (10:00). A genuine no-time-specified booking
     * (route (c)) is made at that moment.
     *
     * Per the vacated-position-reuse rule (§8.3, §8.3.2 v8),
     * `isPositionAvailableForForwardSearch()` treats position 10 as available
     * because it is only in `claimedKeys`, not `liveClaimedKeys`, and the
     * elapsed-time guard does not skip it because 11:15 is not before 10:00
     * (no cascaded time is supplied here, so the grid time is used). The
     * forward loop therefore reaches position 10 and reuses its key and its
     * own number.
     */
    public function test_a_vacated_position_whose_nominal_time_is_still_future_is_reused(): void
    {
        $liveKeys = [1000, 2000, 3000, 4000, 5000, 6000, 7000, 8000, 9000, 11000];
        $allKeys = [...$liveKeys, 10000];

        $result = $this->service->claim(
            $this->placementWithVacancy($allKeys, $liveKeys),
            $this->at('10:00'),
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(10, $result->position, 'The vacated position should be reused, not position 32/12/append.');
        $this->assertSame(10000, $result->sortKey);
        $this->assertSame(10, $result->queueNumber, 'The vacated place gives its own number to its next occupant (§8.3.2).');
    }

    /**
     * Counterpart: the vacated position's nominal time (09:30, position 3)
     * has already passed relative to "now" (10:00). The
     * `nominalTimeFor($position)->lessThan($now)` guard in
     * `claimFirstForwardPosition()` skips it — same as it would skip any
     * ordinary unclaimed-but-elapsed position — so it is NOT reused; the
     * search continues to the next position whose nominal time has not
     * elapsed and which is not already live-claimed.
     */
    public function test_a_vacated_position_whose_nominal_time_has_passed_is_not_reused(): void
    {
        $liveKeys = [1000, 2000, 4000, 5000, 6000, 7000, 8000, 9000, 10000, 11000];
        $allKeys = [...$liveKeys, 3000];

        $result = $this->service->claim(
            $this->placementWithVacancy($allKeys, $liveKeys),
            $this->at('10:00'),
        );

        $this->assertTrue($result->isPlaced());
        $this->assertNotSame(3, $result->position, 'Position 3 (09:30) has already elapsed by 10:00 and must not be reused.');
        $this->assertSame(12, $result->position, 'Every other position 1-11 is live-claimed, so the map is exhausted forward.');
    }

    // ------------------------------ diagnostic: Anomaly 2 (postponement to a specific time)

    /**
     * Diagnostic reproduction for the reported anomaly: postponing to a clock
     * time that is not aligned to the session's consultation-duration grid
     * (duration 15 min; target 09:22, 7 minutes past the 09:15 boundary).
     *
     * `SessionPlacement::positionAt()` buckets by
     * `intdiv(elapsedMinutes, durationMinutes) + 1`, a floor division, so
     * 09:22 resolves to position 2 (nominal 09:15) — the literal 09:22 is
     * never preserved as the resulting Expected Time. This matches Spec
     * §8.4 step 1's own wording for route (b): "the specific unclaimed slot
     * that time maps to", not the literal time — see
     * docs/SCHEDULING_ALGORITHM_SPECIFICATION.md line ~527. Postponement's
     * `target_time` is confirmed (§8.5 note, same file, "routed through the
     * identical mechanism") to go through this same bucketing, not a
     * separate literal-time path.
     */
    public function test_a_requested_time_lands_on_its_grid_bucket_not_the_literal_clock_value(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('08:00'), $this->at('09:22'));

        $this->assertSame(PlacementRoute::DirectedSlotClaim, $result->route);
        $this->assertSame(2, $result->position, '09:22 floors into position 2, whose nominal time is 09:15, not 09:22.');
        $this->assertSame(2000, $result->sortKey);
    }

    /**
     * The cap on how many insertions one gap may hold (§8.5, 3 per gap) counts
     * every key ever issued in the gap, and a fourth is refused outright.
     */
    public function test_the_3_per_gap_cap_refuses_a_fourth_insertion(): void
    {
        $result = $this->service->claim(
            $this->placement(claimedKeys: [
                2000, 2250, 2500, 2750, 3000, // position 2, three insertions, position 3
            ]),
            $this->at('08:00'),
            $this->at('09:20'), // inside position 2's window
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::GapFull, $result->refusal);
    }
}

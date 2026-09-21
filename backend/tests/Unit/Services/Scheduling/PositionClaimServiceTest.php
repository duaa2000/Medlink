<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\BookingChannel;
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
     * Spec §8.4a (v7): a requested time on a free but elapsed position no
     * longer silently falls back to the forward search (the pre-v7 defect
     * §8.4a closes) — it proposes that same forward alternative and requires
     * explicit confirmation before it is used.
     */
    public function test_a_requested_time_that_has_already_passed_proposes_the_forward_alternative(): void
    {
        $result = $this->service->claim($this->placement(), $this->at('10:00'), $this->at('09:15'));

        $this->assertTrue($result->needsConfirmation());
        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->proposedAlternative->route);
        $this->assertSame(
            5,
            $result->proposedAlternative->position,
            '10:00 falls in position 5, which is the first future one.'
        );
    }

    /** Confirming the proposal above accepts that same forward alternative directly. */
    public function test_confirming_the_proposal_claims_the_forward_alternative(): void
    {
        $result = $this->service->claim(
            $this->placement(),
            $this->at('10:00'),
            $this->at('09:15'),
            confirmProposedAlternative: true,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(PlacementRoute::ForwardSlotClaim, $result->route);
        $this->assertSame(5, $result->position);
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
     * Per the v7 §8.3 (proposed) vacated-position-reuse rule,
     * `isPositionAvailableForForwardSearch()` treats position 10 as available
     * because it is only in `claimedKeys`, not `liveClaimedKeys`, and the
     * `nominalTimeFor(10)->lessThan($now)` guard does not skip it because
     * 11:15 is not before 10:00. The forward loop therefore reaches position
     * 10 and reuses its key with a freshly-issued queue number.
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
        $this->assertNotSame(10, $result->queueNumber, 'Position 10 own number stays reserved by the cancelled visit.');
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

    // =================================================================
    // Decision B (2026-09-21) — same-gap collision/spacing for
    // resolveGapInsertionTime(), resolving the former Open Question 6.
    // =================================================================

    /** No existing siblings in the gap — the requested time is used exactly as-is. */
    public function test_gap_insertion_time_is_unchanged_when_no_sibling_exists(): void
    {
        $resolved = $this->service->resolveGapInsertionTime($this->at('09:07'), [], 15);

        $this->assertTrue($resolved->equalTo($this->at('09:07')));
    }

    /** A tie with an existing sibling is shifted later by exactly one consultation duration. */
    public function test_gap_insertion_time_ties_with_a_sibling_are_shifted_later_by_one_duration(): void
    {
        $resolved = $this->service->resolveGapInsertionTime(
            $this->at('09:07'),
            [$this->at('09:07')],
            15,
        );

        $this->assertTrue($resolved->equalTo($this->at('09:22')));
    }

    /** A near-tie (landing within less than D of a sibling) is also shifted clear. */
    public function test_gap_insertion_time_within_the_minimum_separation_is_shifted_clear(): void
    {
        $resolved = $this->service->resolveGapInsertionTime(
            $this->at('09:10'), // 3 minutes after the sibling — less than D=15
            [$this->at('09:07')],
            15,
        );

        $this->assertTrue($resolved->equalTo($this->at('09:22')), 'Shifted to exactly one duration after the sibling it collided with.');
    }

    /** A request already clear of every sibling by at least D is never shifted. */
    public function test_gap_insertion_time_already_clear_is_unchanged(): void
    {
        $resolved = $this->service->resolveGapInsertionTime(
            $this->at('09:30'), // 23 minutes after the sibling — already >= D=15
            [$this->at('09:07')],
            15,
        );

        $this->assertTrue($resolved->equalTo($this->at('09:30')));
    }

    /**
     * The cap on how many insertions one gap may hold (§8.5, 3 per gap) is
     * enforced entirely by `insertIntoGapAfter()`'s own key arithmetic,
     * upstream of and independent from this method — Decision B changes
     * only what *Expected Time* a gap insertion computes, never whether it
     * is permitted. A 4th insertion is still rejected outright.
     */
    public function test_the_3_per_gap_cap_is_unaffected_by_decision_b(): void
    {
        $result = $this->service->claim(
            $this->placement(claimedKeys: [
                2000, 2250, 2500, 2750, // position 2 plus 3 already-capped insertions
            ]),
            $this->at('08:00'),
            $this->at('09:20'), // still lands on position 2's window
        );

        $this->assertFalse($result->isPlaced());
        $this->assertSame(PlacementRefusal::GapFull, $result->refusal);
    }

    /** Chained collisions resolve iteratively: shifting past one sibling can land within D of another. */
    public function test_gap_insertion_time_resolves_a_chain_of_collisions(): void
    {
        $resolved = $this->service->resolveGapInsertionTime(
            $this->at('09:07'),
            [$this->at('09:07'), $this->at('09:22')], // two siblings, back to back
            15,
        );

        $this->assertTrue($resolved->equalTo($this->at('09:37')), 'Shifted past both siblings, not just the first.');
    }
}

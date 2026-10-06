<?php

namespace Tests\Unit\Services\Scheduling;

use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\RankState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec v8 §12.2a — the baseline of a place that holds more than one
 * row: a hole's literal time must survive a route (c) occupant taking it over.
 */
class VacatedPlaceRankTest extends TestCase
{
    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    /** One rank at position 1; planned 09:00, 15-minute slots, a flat delay of 20 minutes. */
    private function startOf(RankState $rank): string
    {
        $starts = (new ExpectedTimeCalculator)->cascadingStartTimes(
            $this->at('09:00'),
            15,
            20 * 60,
            [$rank],
            $this->at('08:00'),
        );

        return $starts[0]->format('H:i');
    }

    public function test_a_literal_time_alone_is_the_baseline_as_before(): void
    {
        $rank = new RankState(1, false, null, false, $this->at('09:10'));

        $this->assertSame('09:10', $this->startOf($rank));
    }

    public function test_the_flat_slot_time_applies_when_the_place_also_holds_an_unrequested_row_and_is_later(): void
    {
        // Literal 09:10, flat slot 09:00 + 20 = 09:20: the later one wins.
        $rank = new RankState(1, false, null, false, $this->at('09:10'), flatBaselineAlsoApplies: true);

        $this->assertSame('09:20', $this->startOf($rank));
    }

    public function test_the_literal_time_still_wins_when_it_is_the_later_of_the_two(): void
    {
        $rank = new RankState(1, false, null, false, $this->at('09:40'), flatBaselineAlsoApplies: true);

        $this->assertSame('09:40', $this->startOf($rank));
    }

    public function test_a_place_with_no_slot_ignores_the_flat_term(): void
    {
        $rank = new RankState(null, false, null, false, $this->at('09:10'), flatBaselineAlsoApplies: true);

        $this->assertSame('09:10', $this->startOf($rank));
    }

    public function test_a_hole_is_one_rank_that_still_holds_a_duration(): void
    {
        $calculator = new ExpectedTimeCalculator;
        $room = new RankState(1, false, null, true);          // in the room, overrunning
        $hole = new RankState(2, false, null, false);         // vacated place
        $behind = new RankState(3, false, null, false);

        $starts = $calculator->cascadingStartTimes($this->at('09:00'), 15, 0, [$room, $hole, $behind], $this->at('10:00'));

        $this->assertSame('10:00', $starts[1]->format('H:i'));
        $this->assertSame('10:15', $starts[2]->format('H:i'));
    }
}

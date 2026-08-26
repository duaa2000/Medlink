<?php

namespace Tests\Unit\Services\Scheduling;

use App\Services\Scheduling\ExpectedTimeCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §12 — Expected Time derivation.
 *
 * Pure; no database and no ambient clock. Every case uses a session planned
 * 09:00 with 15-minute consultations.
 */
class ExpectedTimeCalculatorTest extends TestCase
{
    private ExpectedTimeCalculator $calculator;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new ExpectedTimeCalculator;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    private function at(int $rank, int $delaySeconds = 0): string
    {
        return $this->calculator
            ->forRank($this->plannedStart, 15, $delaySeconds, $rank)
            ->format('H:i');
    }

    public function test_ranks_are_spaced_by_one_consultation_duration(): void
    {
        $this->assertSame('09:00', $this->at(1));
        $this->assertSame('09:15', $this->at(2));
        $this->assertSame('09:30', $this->at(3));
        $this->assertSame('10:00', $this->at(5));
    }

    /** §12.1 — the anchor is the PLANNED start; lateness shows up as delay. */
    public function test_delay_shifts_every_rank_by_the_same_amount(): void
    {
        $this->assertSame('09:05', $this->at(1, 300));
        $this->assertSame('09:20', $this->at(2, 300));
        $this->assertSame('09:35', $this->at(3, 300));
    }

    /**
     * §12.7 rule 3 — consecutive Expected Times are never closer together than
     * the consultation duration, whatever the delay.
     */
    public function test_consecutive_times_are_never_closer_than_the_duration(): void
    {
        foreach ([0, 300, 3600] as $delay) {
            for ($rank = 1; $rank < 20; $rank++) {
                $gap = $this->calculator->forRank($this->plannedStart, 15, $delay, $rank)
                    ->diffInMinutes($this->calculator->forRank($this->plannedStart, 15, $delay, $rank + 1));

                $this->assertSame(15.0, (float) $gap, "rank {$rank}, delay {$delay}");
            }
        }
    }

    /** §12.7 rule 1 — no two appointments ever share an Expected Time. */
    public function test_no_two_ranks_share_a_time(): void
    {
        $times = [];

        for ($rank = 1; $rank <= 40; $rank++) {
            $times[] = $this->at($rank, 900);
        }

        $this->assertSame($times, array_unique($times));
    }

    /**
     * §12.6, expressed as the structural property the design relies on: the
     * result is non-decreasing in delay, and delay itself never decreases, so a
     * published time can never come out earlier.
     */
    public function test_a_time_never_moves_earlier_as_delay_grows(): void
    {
        $previous = $this->calculator->forRank($this->plannedStart, 15, 0, 7);

        foreach (range(0, 7200, 60) as $delay) {
            $current = $this->calculator->forRank($this->plannedStart, 15, $delay, 7);

            $this->assertGreaterThanOrEqual($previous->getTimestamp(), $current->getTimestamp());

            $previous = $current;
        }
    }

    /** §12.2 — one duration after the Expected Time, so an on-time run slips nothing. */
    public function test_the_assumed_end_is_one_duration_after_the_expected_time(): void
    {
        $this->assertSame(
            '09:45',
            $this->calculator->assumedEndFor($this->plannedStart, 15, 0, 3)->format('H:i')
        );
    }

    public function test_rank_comes_from_the_ordering_key(): void
    {
        $keys = [1000, 2000, 2500, 3000];

        $this->assertSame(1, $this->calculator->rankOf($keys, 1000));
        $this->assertSame(3, $this->calculator->rankOf($keys, 2500));
        $this->assertSame(4, $this->calculator->rankOf($keys, 3000));
        $this->assertNull($this->calculator->rankOf($keys, 9999));
    }

    /**
     * The reason cancelled appointments keep their slot in the ordering: an
     * insertion pushes later patients later, and a departure must NOT pull them
     * earlier (§11, §13). Both are properties of the key list the caller passes.
     */
    public function test_an_insertion_pushes_later_appointments_later(): void
    {
        $before = $this->calculator->forSession($this->plannedStart, 15, 0, [1000, 2000, 3000]);
        $after = $this->calculator->forSession($this->plannedStart, 15, 0, [1000, 2000, 2500, 3000]);

        $this->assertSame('09:30', $before[3000]->format('H:i'));
        $this->assertSame('09:45', $after[3000]->format('H:i'));
        $this->assertSame('09:00', $after[1000]->format('H:i'), 'Nobody ahead of the insertion moves.');
    }

    public function test_a_whole_session_is_keyed_by_sort_key(): void
    {
        $times = $this->calculator->forSession($this->plannedStart, 15, 600, [1000, 2000, 3000]);

        $this->assertSame(['09:10', '09:25', '09:40'], array_map(
            static fn (CarbonImmutable $t): string => $t->format('H:i'),
            array_values($times),
        ));
        $this->assertSame([1000, 2000, 3000], array_keys($times));
    }
}

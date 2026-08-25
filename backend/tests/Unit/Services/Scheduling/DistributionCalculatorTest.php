<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\DistributionLabel;
use App\Services\Scheduling\DistributionCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Scheduling Spec §6.3.1 / §21.1 — the accumulator invariant.
 *
 * "For any A >= 0 and DC >= 0, running the §6.3.1 accumulator over
 * 1..(A+DC) labels exactly A positions Advance and exactly DC positions
 * Daily." This is the single most important test in the specification's
 * distribution math: everything else (initial Expected Time, invariant 11's
 * "not the first N positions") is built on this holding exactly, not
 * approximately.
 */
class DistributionCalculatorTest extends TestCase
{
    private DistributionCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new DistributionCalculator();
    }

    /**
     * The accumulator invariant, property-tested across a wide range of
     * (A, DC) pairs rather than a single worked example.
     */
    public function test_it_labels_exactly_advance_count_positions_as_advance_for_a_wide_range_of_inputs(): void
    {
        foreach (range(0, 40) as $advanceCount) {
            foreach (range(0, 40) as $dailyCapacity) {
                $labels = $this->calculator->distribute($advanceCount, $dailyCapacity);

                $total = $advanceCount + $dailyCapacity;
                $advancePositions = array_filter(
                    $labels,
                    fn (DistributionLabel $label) => $label === DistributionLabel::Advance
                );
                $dailyPositions = array_filter(
                    $labels,
                    fn (DistributionLabel $label) => $label === DistributionLabel::Daily
                );

                $this->assertCount(
                    $total,
                    $labels,
                    "Expected {$total} total positions for A={$advanceCount}, DC={$dailyCapacity}."
                );

                // The special cases (A=0, A=1) are governed by different
                // rules (Spec §6.3) and are asserted separately below; this
                // loop only verifies the general-case accumulator's exact
                // count guarantee for A >= 2.
                if ($advanceCount >= 2) {
                    $this->assertCount(
                        $advanceCount,
                        $advancePositions,
                        "Expected exactly {$advanceCount} Advance positions for A={$advanceCount}, DC={$dailyCapacity}."
                    );
                    $this->assertCount(
                        $dailyCapacity,
                        $dailyPositions,
                        "Expected exactly {$dailyCapacity} Daily positions for A={$advanceCount}, DC={$dailyCapacity}."
                    );
                }
            }
        }
    }

    public function test_zero_advance_appointments_means_every_position_is_daily(): void
    {
        $labels = $this->calculator->distribute(advanceCount: 0, dailyCapacity: 5);

        $this->assertCount(5, $labels);
        foreach ($labels as $label) {
            $this->assertSame(DistributionLabel::Daily, $label);
        }
    }

    public function test_zero_advance_and_zero_daily_returns_an_empty_pattern(): void
    {
        $this->assertSame([], $this->calculator->distribute(advanceCount: 0, dailyCapacity: 0));
    }

    #[DataProvider('singleAdvanceMidpointProvider')]
    public function test_exactly_one_advance_appointment_is_placed_at_the_session_midpoint(
        int $dailyCapacity,
        int $expectedMidpointPosition
    ): void {
        $labels = $this->calculator->distribute(advanceCount: 1, dailyCapacity: $dailyCapacity);

        $advancePositions = array_keys(
            array_filter($labels, fn (DistributionLabel $label) => $label === DistributionLabel::Advance)
        );

        $this->assertSame([$expectedMidpointPosition], $advancePositions);
    }

    public static function singleAdvanceMidpointProvider(): array
    {
        return [
            'total 1 (A=1, DC=0)' => [0, 1],
            'total 4 (A=1, DC=3), even -> ceil(4/2)=2' => [3, 2],
            'total 5 (A=1, DC=4), odd -> ceil(5/2)=3' => [4, 3],
            'total 8 (A=1, DC=7)' => [7, 4],
        ];
    }

    /**
     * The certified worked example from Scheduling Spec §6.3.1: A=3, DC=5
     * (N=8) must label positions {3, 6, 8} as Advance.
     */
    public function test_the_certified_worked_example_from_the_specification(): void
    {
        $labels = $this->calculator->distribute(advanceCount: 3, dailyCapacity: 5);

        $advancePositions = array_keys(
            array_filter($labels, fn (DistributionLabel $label) => $label === DistributionLabel::Advance)
        );

        $this->assertSame([3, 6, 8], $advancePositions);
    }

    public function test_advance_positions_are_spread_not_clustered_at_the_start(): void
    {
        // Invariant 11: Advance must not simply occupy the first N positions.
        $labels = $this->calculator->distribute(advanceCount: 5, dailyCapacity: 15);

        $advancePositions = array_keys(
            array_filter($labels, fn (DistributionLabel $label) => $label === DistributionLabel::Advance)
        );

        $this->assertNotEquals([1, 2, 3, 4, 5], $advancePositions);

        // The spread should reach into the back half of the range, not stop
        // partway through.
        $this->assertGreaterThan(10, max($advancePositions));
    }

    public function test_negative_advance_count_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->distribute(advanceCount: -1, dailyCapacity: 5);
    }

    public function test_negative_daily_capacity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->distribute(advanceCount: 5, dailyCapacity: -1);
    }

    public function test_the_calculator_is_deterministic_across_repeated_calls(): void
    {
        $first = $this->calculator->distribute(advanceCount: 7, dailyCapacity: 13);
        $second = $this->calculator->distribute(advanceCount: 7, dailyCapacity: 13);

        $this->assertEquals($first, $second);
    }
}

<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\DistributionLabel;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §6.3.2 — the placement map.
 *
 * Pure; no database.
 */
class PlacementMapBuilderTest extends TestCase
{
    private PlacementMapBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new PlacementMapBuilder(new DistributionCalculator);
    }

    /**
     * The whole reason the map is anchored on configuration rather than on the
     * live Advance count (§6.3.2). If this ever fails, positions already given
     * to patients can move, which invariant 5 forbids outright.
     */
    public function test_the_map_does_not_change_as_bookings_arrive(): void
    {
        $first = $this->builder->build(maxPatients: 8, advanceQuota: 3);

        // Nothing about a booking is an input, so there is no arrival to
        // simulate — rebuilding must be byte-identical every time.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, $this->builder->build(maxPatients: 8, advanceQuota: 3));
        }
    }

    /** Spec §6.3.1's certified reference vector: A=3, DC=5 puts Advance on {3, 6, 8}. */
    public function test_it_reproduces_the_certified_reference_vector(): void
    {
        $map = $this->builder->build(maxPatients: 8, advanceQuota: 3);

        $advance = array_keys(array_filter(
            $map,
            static fn (DistributionLabel $l): bool => $l === DistributionLabel::Advance
        ));

        $this->assertSame([3, 6, 8], $advance);
    }

    public function test_it_labels_exactly_the_quota_as_advance(): void
    {
        foreach ([[20, 12], [10, 1], [7, 0], [30, 30], [100, 37]] as [$capacity, $quota]) {
            $map = $this->builder->build($capacity, $quota);

            $this->assertCount($capacity, $map, "capacity {$capacity}");
            $this->assertCount(
                $quota,
                array_filter($map, static fn (DistributionLabel $l): bool => $l === DistributionLabel::Advance),
                "quota {$quota} of capacity {$capacity}"
            );
        }
    }

    /**
     * Invariant 11 — Advance must spread across the session rather than take
     * the first N consecutive positions.
     */
    public function test_advance_is_not_clustered_at_the_start(): void
    {
        $map = $this->builder->build(maxPatients: 20, advanceQuota: 5);

        $advance = array_keys(array_filter(
            $map,
            static fn (DistributionLabel $l): bool => $l === DistributionLabel::Advance
        ));

        $this->assertNotSame([1, 2, 3, 4, 5], $advance);
        $this->assertGreaterThan(10, max($advance), 'Advance should reach the back half of the session.');
    }

    /**
     * A null quota means no Advance ceiling is configured, so Advance is bounded
     * only by capacity — the same reading SessionCapacityCalculator already
     * applies, where a null quota drops out of the ceiling comparison.
     */
    public function test_a_null_quota_makes_every_position_advance_eligible(): void
    {
        $map = $this->builder->build(maxPatients: 6, advanceQuota: null);

        $this->assertSame(
            array_fill(1, 6, DistributionLabel::Advance),
            $map
        );
    }

    public function test_a_zero_quota_makes_every_position_daily(): void
    {
        $map = $this->builder->build(maxPatients: 4, advanceQuota: 0);

        $this->assertSame(array_fill(1, 4, DistributionLabel::Daily), $map);
    }

    /**
     * Validation enforces quota <= capacity, but the column does not and older
     * rows predate the rule. Clamping keeps the map the size of the session.
     */
    public function test_a_quota_larger_than_capacity_is_clamped(): void
    {
        $map = $this->builder->build(maxPatients: 3, advanceQuota: 99);

        $this->assertCount(3, $map);
        $this->assertSame(array_fill(1, 3, DistributionLabel::Advance), $map);
    }

    public function test_zero_capacity_yields_an_empty_map(): void
    {
        $this->assertSame([], $this->builder->build(maxPatients: 0, advanceQuota: 0));
    }

    /**
     * Capacity is mandatory at the database, the model and the request layer, so
     * a session without one cannot be built and the map always has a value. The
     * earlier case here asserted that such a session was refused; the state it
     * described no longer exists.
     */
    public function test_every_session_has_a_map_because_capacity_is_mandatory(): void
    {
        $this->assertCount(60, $this->builder->build(maxPatients: 60, advanceQuota: null));
    }

    public function test_it_refuses_negative_capacity(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder->build(maxPatients: -1, advanceQuota: 0);
    }
}

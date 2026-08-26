<?php

namespace Tests\Unit\Services\Sessions;

use App\Services\Sessions\SessionDelayService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §12.3a — pre-start delay.
 *
 * Pure; no database and no ambient clock.
 */
class SessionDelayServiceTest extends TestCase
{
    private SessionDelayService $delay;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->delay = new SessionDelayService;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    private function minutesAfter(int $minutes): int
    {
        return $this->delay->preStartDelayMinutes(
            $this->plannedStart,
            $this->plannedStart->addMinutes($minutes),
        );
    }

    /** The approved step table: 0-4 to 0, 5-9 to 5, 10-14 to 10, 15-19 to 15. */
    public function test_delay_accrues_in_five_minute_floor_steps(): void
    {
        $expected = [
            0 => 0, 1 => 0, 4 => 0,
            5 => 5, 6 => 5, 9 => 5,
            10 => 10, 14 => 10,
            15 => 15, 19 => 15,
            20 => 20,
        ];

        foreach ($expected as $elapsed => $reported) {
            $this->assertSame($reported, $this->minutesAfter($elapsed), "{$elapsed} minutes elapsed");
        }
    }

    /**
     * Floor, not ceiling. A patient is never told the doctor is five minutes
     * late one second past the hour.
     */
    public function test_no_delay_is_reported_in_the_first_seconds_after_the_planned_start(): void
    {
        $this->assertSame(
            0,
            $this->delay->preStartDelayMinutes($this->plannedStart, $this->plannedStart->addSecond()),
        );
    }

    public function test_there_is_no_delay_before_the_planned_start(): void
    {
        $this->assertSame(0, $this->minutesAfter(-1));
        $this->assertSame(0, $this->minutesAfter(-60));
        $this->assertSame(0, $this->minutesAfter(0));
    }

    /** §12.6 holds while the delay accrues because the value only ever grows. */
    public function test_the_reported_delay_never_decreases_as_time_passes(): void
    {
        $previous = 0;

        for ($elapsed = 0; $elapsed <= 180; $elapsed++) {
            $current = $this->minutesAfter($elapsed);

            $this->assertGreaterThanOrEqual($previous, $current, "at {$elapsed} minutes");

            $previous = $current;
        }
    }

    /**
     * The approved reference case: planned 09:00, started 09:07, frozen at
     * **5** minutes rather than 7. Freezing at the last step the patients were
     * shown means nothing published moves at the instant of starting.
     */
    public function test_the_frozen_delay_is_the_last_step_shown_not_the_exact_interval(): void
    {
        $startedAt = CarbonImmutable::parse('2026-08-25 09:07:00');

        $this->assertSame(5 * 60, $this->delay->frozenDelaySeconds($this->plannedStart, $startedAt));
    }

    public function test_starting_on_time_freezes_no_delay(): void
    {
        $this->assertSame(0, $this->delay->frozenDelaySeconds($this->plannedStart, $this->plannedStart));
    }

    public function test_the_frozen_delay_is_expressed_in_seconds(): void
    {
        $startedAt = $this->plannedStart->addMinutes(40);

        $this->assertSame(40 * 60, $this->delay->frozenDelaySeconds($this->plannedStart, $startedAt));
    }

    // ------------------------------------------------- slip (Spec 12.2/12.3)

    public function test_a_consultation_running_over_contributes_its_overrun(): void
    {
        $assumedEnd = CarbonImmutable::parse('2026-08-25 09:15:00');

        $this->assertSame(180, $this->delay->slipSeconds($assumedEnd, $assumedEnd->addSeconds(180)));
    }

    /**
     * The rule that keeps the accumulator monotonic, and with it the
     * never-earlier guarantee: an early finish contributes nothing rather than
     * a negative amount.
     */
    public function test_a_consultation_finishing_early_contributes_nothing(): void
    {
        $assumedEnd = CarbonImmutable::parse('2026-08-25 09:15:00');

        $this->assertSame(0, $this->delay->slipSeconds($assumedEnd, $assumedEnd->subMinutes(10)));
        $this->assertSame(0, $this->delay->slipSeconds($assumedEnd, $assumedEnd));
    }

    // ------------------------------------------------ interruption (Spec 14.2)

    public function test_an_interruption_lasts_from_pause_to_resume(): void
    {
        $pausedAt = CarbonImmutable::parse('2026-08-25 10:00:00');

        $this->assertSame(
            25 * 60,
            $this->delay->interruptionSeconds($pausedAt, $pausedAt->addMinutes(25))
        );
    }

    public function test_an_interruption_can_never_be_negative(): void
    {
        $pausedAt = CarbonImmutable::parse('2026-08-25 10:00:00');

        $this->assertSame(0, $this->delay->interruptionSeconds($pausedAt, $pausedAt->subMinute()));
    }
}

<?php

namespace Tests\Unit\Services\Scheduling;

use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\RankState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Scheduling Spec §12.2a (v7, proposed) — the per-appointment cascading
 * recurrence, replacing the flat session-wide `Δ` propagation.
 *
 * Pure; no database and no ambient clock, mirroring ExpectedTimeCalculatorTest.
 * Every case uses a session planned 09:00 with 15-minute consultations —
 * position `p` therefore owns nominal time `09:00 + (p-1) * 15min`.
 */
class CascadingStartTimesTest extends TestCase
{
    private ExpectedTimeCalculator $calculator;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new ExpectedTimeCalculator;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 09:00:00');
    }

    private function pending(int $position): RankState
    {
        return new RankState(slotPosition: $position, isCompleted: false, endedAt: null, isInProgress: false);
    }

    private function completed(int $position, string $endedAt): RankState
    {
        return new RankState(
            slotPosition: $position,
            isCompleted: true,
            endedAt: CarbonImmutable::parse($endedAt),
            isInProgress: false,
        );
    }

    private function inProgress(int $position): RankState
    {
        return new RankState(slotPosition: $position, isCompleted: false, endedAt: null, isInProgress: true);
    }

    /** @param  string  $requestedTime  "HH:MM:SS" on the fixture's own 2026-08-25 date. */
    private function directed(?int $position, string $requestedTime): RankState
    {
        return new RankState(
            slotPosition: $position,
            isCompleted: false,
            endedAt: null,
            isInProgress: false,
            requestedSlotTime: CarbonImmutable::parse("2026-08-25 {$requestedTime}"),
        );
    }

    private function starts(
        array $ranks,
        string $now = '2026-08-25 09:00:00',
        int $flatDelaySeconds = 0,
        ?CarbonImmutable $initialEffectiveFinish = null,
    ): array {
        return array_map(
            static fn (CarbonImmutable $start): string => $start->format('H:i'),
            $this->calculator->cascadingStartTimes(
                $this->plannedStart,
                15,
                $flatDelaySeconds,
                $ranks,
                CarbonImmutable::parse($now),
                $initialEffectiveFinish,
            ),
        );
    }

    /**
     * §12.2a worked example, row 1: a consultation nominally 09:00–09:15
     * actually finishes at 09:25 (10 minutes of slip). The next claimed
     * appointment, nominally 09:15, cascades to 09:25.
     */
    public function test_a_late_completion_cascades_to_the_immediately_following_rank(): void
    {
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 09:25:00'),
            $this->pending(2),
        ], now: '2026-08-25 09:30:00');

        $this->assertSame('09:00', $starts[0]);
        $this->assertSame('09:25', $starts[1]);
    }

    /**
     * §12.2a worked example, row 2: the next claimed appointment's own nominal
     * slot was already 09:30 (an unclaimed position sat between them) — it
     * does not move, because it has enough natural slack to absorb the slip.
     */
    public function test_a_natural_gap_absorbs_the_slip_completely(): void
    {
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 09:25:00'),
            // Position 3 (09:30) — position 2 was never claimed.
            $this->pending(3),
        ], now: '2026-08-25 09:30:00');

        $this->assertSame('09:30', $starts[1]);
    }

    /**
     * §12.2a worked example, row 3: once the absorbing appointment itself
     * finishes on time, nothing after it moves either — the cascade is fully
     * absorbed and does not "carry over" residually.
     */
    public function test_full_absorption_does_not_carry_over_to_a_later_rank(): void
    {
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 09:25:00'),
            // Position 3 (09:30), finishing exactly on time at 09:45.
            $this->completed(3, '2026-08-25 09:45:00'),
            // Position 5 (10:00).
            $this->pending(5),
        ], now: '2026-08-25 10:00:00');

        $this->assertSame('10:00', $starts[2]);
    }

    /**
     * A delay large enough to reach past several naturally-slack positions
     * reaches exactly as far as the arithmetic carries it — no special-cased
     * "how far" branch, it falls out of the recurrence.
     */
    public function test_a_large_delay_reaches_a_non_consecutive_rank(): void
    {
        // Position 1 slips 50 minutes (finishes 09:50), well past position 2
        // (09:15) and position 3 (09:30), reaching all the way to rank 3.
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 09:50:00'),
            $this->pending(2),
            $this->pending(3),
        ], now: '2026-08-25 10:00:00');

        $this->assertSame('09:50', $starts[1]);
        // Rank 2's finish (09:50 + 15min = 10:05) exceeds rank 3's own nominal
        // slot (09:30), so rank 3 cascades again, to 10:05.
        $this->assertSame('10:05', $starts[2]);
    }

    /**
     * v7 §12.2a — a live, still-running overrun is visible before completion,
     * to the exact minute, not only once the consultation is marked complete.
     */
    public function test_a_live_in_progress_overrun_is_visible_before_completion(): void
    {
        $starts = $this->starts([
            $this->inProgress(1),
            $this->pending(2),
        ], now: '2026-08-25 09:21:00');

        $this->assertSame('09:21', $starts[1]);
    }

    /** An in_progress visit not yet past its own nominal finish cascades nothing. */
    public function test_an_in_progress_visit_within_its_own_slot_cascades_nothing(): void
    {
        $starts = $this->starts([
            $this->inProgress(1),
            $this->pending(2),
        ], now: '2026-08-25 09:10:00');

        $this->assertSame('09:15', $starts[1]);
    }

    /**
     * A gap-inserted rank (§8.5) owns no position of its own — its
     * `nominal_slot_time` term is absent, so its start is pure
     * `effective_finish(r-1)`, and it still consumes one full `D` passing it
     * on to the next rank, exactly as the old rank-based reconciliation did
     * (§12.1a), without a separate formula.
     */
    public function test_a_keyless_gap_inserted_rank_still_consumes_one_duration(): void
    {
        $keyless = new RankState(slotPosition: null, isCompleted: false, endedAt: null, isInProgress: false);

        $starts = $this->starts([
            $this->pending(1),   // 09:00
            $keyless,            // gap insertion between positions 1 and 2
            $this->pending(2),   // canonical position 2, nominal 09:15
        ], now: '2026-08-25 09:00:00');

        $this->assertSame('09:00', $starts[0]);
        // The gap insertion's start is effective_finish(rank 1) = 09:15.
        $this->assertSame('09:15', $starts[1]);
        // Rank 3 (canonical position 2, nominal 09:15) is pushed to the gap
        // insertion's own finish, 09:30 — one full duration later than its
        // own nominal slot, because someone now sits ahead of it.
        $this->assertSame('09:30', $starts[2]);
    }

    /** A completed, on-time consultation cascades nothing to the next rank. */
    public function test_an_on_time_completion_cascades_nothing(): void
    {
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 09:15:00'),
            $this->pending(2),
        ], now: '2026-08-25 09:20:00');

        $this->assertSame('09:15', $starts[1]);
    }

    // =================================================================
    // Spec §12.2b (Decision date 2026-09-21) — requested-time isolation
    // =================================================================

    /**
     * A directed/gap-inserted rank publishes exactly its own literal
     * requested time when nothing genuinely ahead of it overruns — no Δ term
     * at all, regardless of the flat delay every ordinary rank still carries.
     */
    public function test_a_directed_rank_publishes_the_literal_requested_time_with_no_flat_delay(): void
    {
        $starts = $this->starts([
            $this->pending(1), // ordinary, nominal 09:00 + flat Δ
            $this->directed(11, '10:30:00'),
        ], now: '2026-08-25 10:35:00', flatDelaySeconds: 110 * 60);

        // Rank 1 (ordinary): 09:00 + 110min = 10:50.
        $this->assertSame('10:50', $starts[0]);
    }

    /**
     * Same rank, but its own predecessor is a genuinely-overrunning ordinary
     * appointment: the cascade's `max()` still raises it exactly as it would
     * any other rank — the fix changes the floor, never the ceiling.
     */
    public function test_a_directed_rank_is_still_raised_by_a_genuinely_overrunning_predecessor(): void
    {
        $starts = $this->starts([
            $this->completed(1, '2026-08-25 10:50:00'), // finished late
            $this->directed(null, '10:30:00'), // gap insertion, literal 10:30
        ], now: '2026-08-25 10:35:00');

        // effective_finish(1) = 10:50 > nominal(2) = 10:30, so max() raises it.
        $this->assertSame('10:50', $starts[1]);
    }

    /**
     * A directed rank's own literal time is used even without a slot position
     * (gap insertion) — but rank 1's own ordinary finish (09:00 + 15min =
     * 09:15, exactly one consultation duration, per the existing
     * "a keyless gap inserted rank still consumes one duration" case above)
     * still raises it via `max()`, since 09:07 falls before that.
     */
    public function test_a_gap_inserted_rank_uses_its_literal_time_unsnapped(): void
    {
        $starts = $this->starts([
            $this->pending(1),
            $this->directed(null, '09:20:00'), // no slotPosition — a gap insertion, clear of rank 1's finish
        ], now: '2026-08-25 09:00:00');

        $this->assertSame('09:20', $starts[1]);
    }

    /**
     * Decision A (2026-09-21) — pre-Start live delay visibility via a virtual
     * rank-0 predecessor. Rank 1, itself a directed booking whose own nominal
     * never carries Δ, still sees the session's live pre-start lateness
     * through `max(nominal(1), effective_finish(0))`.
     */
    public function test_decision_a_virtual_predecessor_reaches_a_directed_rank_1(): void
    {
        $liveDelay = $this->plannedStart->addMinutes(45); // e.g. 45min live pre-start delay

        $starts = $this->starts([
            $this->directed(1, '09:05:00'), // literal time, earlier than the live delay
        ], now: '2026-08-25 09:50:00', initialEffectiveFinish: $liveDelay);

        // max(09:05 literal, 09:45 virtual predecessor) = 09:45.
        $this->assertSame('09:45', $starts[0]);
    }

    /** Decision A's virtual predecessor never lowers a rank whose own literal time is already later. */
    public function test_decision_a_virtual_predecessor_never_lowers_a_later_literal_time(): void
    {
        $liveDelay = $this->plannedStart->addMinutes(10);

        $starts = $this->starts([
            $this->directed(1, '09:30:00'),
        ], now: '2026-08-25 09:15:00', initialEffectiveFinish: $liveDelay);

        $this->assertSame('09:30', $starts[0]);
    }

    /** Without Decision A's seed (post-Start, or the default), rank 1 has no predecessor at all — unchanged behaviour. */
    public function test_no_virtual_predecessor_by_default_reproduces_todays_behaviour(): void
    {
        $starts = $this->starts([
            $this->pending(1),
        ], now: '2026-08-25 09:00:00', flatDelaySeconds: 0, initialEffectiveFinish: null);

        $this->assertSame('09:00', $starts[0]);
    }
}

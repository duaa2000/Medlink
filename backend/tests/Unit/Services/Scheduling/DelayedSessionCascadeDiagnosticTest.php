<?php

namespace Tests\Unit\Services\Scheduling;

use App\Enums\BookingChannel;
use App\Services\Scheduling\DistributionCalculator;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\PlacementMapBuilder;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\RankState;
use App\Services\Scheduling\SessionPlacement;
use App\Services\Sessions\SessionDelayService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Diagnostic reproduction for two field reports against a session that runs
 * far behind its planned start with the explicit Start action pressed late:
 *
 *  - Observation 1: a staff-directed booking at a nominal afternoon slot
 *    (15:45) shows an Expected Time hours later than the requested time.
 *  - Observation 3: whether a no-time ("forward") booking made in the same
 *    delayed session shows the same kind of nominal-vs-cascaded gap, via the
 *    same underlying mechanism.
 *
 * Pure; no database and no ambient clock — mirrors the conventions of
 * ExpectedTimeCalculatorTest and PositionClaimServiceTest. Fixes a session
 * planned 07:00 with 15-minute consultations and 40 positions, so position p
 * sits at 07:00 + (p-1) x 15min undelayed, running through position 40
 * (07:00 + 39*15min = 16:45), comfortably past the 15:45 booking under test.
 */
class DelayedSessionCascadeDiagnosticTest extends TestCase
{
    private const DURATION_MINUTES = 15;

    private const CAPACITY = 40;

    private ExpectedTimeCalculator $calculator;

    private PositionClaimService $claimService;

    private SessionDelayService $delayService;

    private CarbonImmutable $plannedStart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new ExpectedTimeCalculator;
        $this->claimService = new PositionClaimService;
        $this->delayService = new SessionDelayService;
        $this->plannedStart = CarbonImmutable::parse('2026-08-25 07:00:00');
    }

    private function placement(array $claimedKeys = []): SessionPlacement
    {
        $map = (new PlacementMapBuilder(new DistributionCalculator))->build(self::CAPACITY, null);

        return new SessionPlacement($this->plannedStart, self::DURATION_MINUTES, $map, $claimedKeys);
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-08-25 {$time}:00");
    }

    /**
     * §12.3a: the session is not started until staff press Start, at 11:15 —
     * 4h15m (255 minutes) after the 07:00 planned start. 255 is already a
     * multiple of 5, so the floor(elapsed/5)*5 step changes nothing here; this
     * is deliberately the "clean" case so the whole gap traces to one cause.
     */
    private function frozenPreStartDelaySeconds(): int
    {
        $startedAt = $this->at('11:15');

        return $this->delayService->frozenDelaySeconds($this->plannedStart, $startedAt);
    }

    /**
     * Builds the cascade's rank list for a session where every appointment
     * from position 1 through `$positionCount` is booked (not yet examined,
     * not cancelled) and holds its canonical position/key — i.e. nobody has
     * been called yet, only the schedule itself has drifted by the frozen
     * pre-start delay.
     *
     * @return list<RankState>
     */
    private function fullyBookedRanks(int $positionCount): array
    {
        return array_map(
            static fn (int $position): RankState => new RankState(
                slotPosition: $position,
                isCompleted: false,
                endedAt: null,
                isInProgress: false,
            ),
            range(1, $positionCount),
        );
    }

    /**
     * As `fullyBookedRanks()`, except the last position is a directed
     * appointment carrying its own literal `requestedSlotTime` (Spec §12.2b,
     * Decision date 2026-09-21) instead of an ordinary flat-Δ nominal.
     *
     * @return list<RankState>
     */
    private function fullyBookedRanksWithDirectedLast(int $positionCount, CarbonImmutable $requestedTime): array
    {
        $ranks = $this->fullyBookedRanks($positionCount);

        $ranks[$positionCount - 1] = new RankState(
            slotPosition: $positionCount,
            isCompleted: false,
            endedAt: null,
            isInProgress: false,
            requestedSlotTime: $requestedTime,
        );

        return $ranks;
    }

    // --------------------------------------------------- Observation 1

    /**
     * Step 1 (docblock quote, `SessionPlacement::nominalTimeFor()`):
     *
     *     public function nominalTimeFor(int $position): CarbonImmutable
     *     {
     *         return $this->plannedStart->addMinutes(($position - 1) * $this->durationMinutes);
     *     }
     *
     * Anchored on `plannedStart` alone — no delay parameter exists on
     * `SessionPlacement` at all, so a directed booking's *position* cannot be
     * affected by how late the session actually started.
     */
    public function test_placement_position_for_a_directed_booking_is_computed_from_planned_start_only(): void
    {
        $result = $this->claimService->claim(
            $this->placement(),
            now: $this->at('15:45'), // booking made at the requested moment itself
            requestedTime: $this->at('15:45'),
            channel: BookingChannel::Daily,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(36, $result->position, '07:00 + 35 x 15min = 15:45.');
        $this->assertSame(36000, $result->sortKey);

        // Placement is delay-blind: an otherwise-identical session that never
        // ran late resolves 15:45 to the exact same position.
        $onTimeResult = $this->claimService->claim(
            $this->placement(),
            now: $this->at('15:45'),
            requestedTime: $this->at('15:45'),
            channel: BookingChannel::Daily,
        );
        $this->assertSame($result->position, $onTimeResult->position);
    }

    /**
     * **Superseded by Spec §12.2b (Decision date 2026-09-21) — assertions
     * updated to the corrected values as part of promoting this diagnostic
     * into permanent regression coverage.** This test originally proved the
     * *bug* this section fixes: a directed booking's own `nominal_slot_time`
     * included the flat pre-start Δ identically to an ordinary rank, because
     * nothing distinguished them. It no longer does — a directed rank now
     * carries its own `requestedSlotTime` (RankState), which
     * `cascadingStartTimes()` uses as `nominal` with **no** Δ term at all.
     *
     * This scenario is deliberately still the *fully booked* worst case (every
     * position 1-40 already holds an ordinary, flat-Δ appointment), which is
     * exactly why the corrected Expected Time at position 36 is **still**
     * 20:00 — not because Δ was added back to rank 36's own nominal (it
     * wasn't), but because `max(nominal(36), effective_finish(35))` picks up
     * rank 35's own flat-Δ-inflated `finish`, which is later than 15:45. This
     * is the cascade doing exactly what §12.2b's redline documents: "delay
     * that happens after creation, or is still genuinely in effect when this
     * appointment's turn comes, affects it live." See the next test for the
     * case that actually demonstrates the fix — a directed booking with
     * nothing genuinely overrunning immediately ahead of it.
     */
    public function test_a_directed_booking_behind_a_fully_booked_overrunning_queue_is_still_raised_by_the_cascade(): void
    {
        $flatDelaySeconds = $this->frozenPreStartDelaySeconds();
        $this->assertSame(4 * 3600 + 15 * 60, $flatDelaySeconds, 'Sanity check: 255 minutes, already step-aligned.');

        $ranks = $this->fullyBookedRanksWithDirectedLast(self::CAPACITY, $this->at('15:45'));

        $starts = $this->calculator->cascadingStartTimes(
            $this->plannedStart,
            self::DURATION_MINUTES,
            $flatDelaySeconds,
            $ranks,
            now: $this->at('15:45'),
        );

        // Rank 36 (index 35)'s own nominal is now the literal 15:45, with no
        // Δ — but rank 35's own flat-Δ nominal/finish (07:00 + 34*15min +
        // 4:15 + 15min = 20:00) still exceeds it, so max() correctly raises
        // rank 36 to 20:00 rather than publishing the literal 15:45 ahead of
        // a queue that is genuinely still running that late.
        $this->assertSame('20:00', $starts[35]->format('H:i'));

        // Ranks 1-35 are untouched ordinary bookings — still fully flat-Δ,
        // exactly as §12.2b leaves route (c) alone.
        foreach ([1, 10, 20, 35] as $rank) {
            $nominalUndelayed = $this->plannedStart->addMinutes(($rank - 1) * self::DURATION_MINUTES);
            $offsetSeconds = $starts[$rank - 1]->getTimestamp() - $nominalUndelayed->getTimestamp();
            $this->assertSame(
                $flatDelaySeconds,
                $offsetSeconds,
                "Rank {$rank}: unaffected ordinary rank should still show exactly the flat pre-start delay."
            );
        }
    }

    /**
     * **New (Spec §12.2b, Decision date 2026-09-21) — the actual fix.** Same
     * 4h15m frozen pre-start delay, same literal 15:45 request, but now the
     * only appointment genuinely ahead of the directed booking in the queue
     * is a single early one (position 1) that finishes hours before 15:45 —
     * the realistic shape of the bug report this section fixes, where a
     * directed booking is not, in fact, queued directly behind 34 other
     * overrunning appointments. `max(nominal(2), effective_finish(1))` now
     * correctly publishes the literal requested time, not `15:45 + Δ =
     * 20:00`.
     */
    public function test_a_directed_booking_with_no_genuine_overrun_ahead_of_it_publishes_the_literal_requested_time(): void
    {
        $flatDelaySeconds = $this->frozenPreStartDelaySeconds();

        $ranks = [
            new RankState(slotPosition: 1, isCompleted: false, endedAt: null, isInProgress: false),
            new RankState(
                slotPosition: 36,
                isCompleted: false,
                endedAt: null,
                isInProgress: false,
                requestedSlotTime: $this->at('15:45'),
            ),
        ];

        $starts = $this->calculator->cascadingStartTimes(
            $this->plannedStart,
            self::DURATION_MINUTES,
            $flatDelaySeconds,
            $ranks,
            now: $this->at('15:45'),
        );

        // Rank 1's own finish: 07:00 + 4:15 (flat Δ) + 15min = 11:30 — well
        // before 15:45, so it imposes no ceiling on rank 2.
        $this->assertSame('11:30', $starts[0]->addMinutes(self::DURATION_MINUTES)->format('H:i'));
        // Rank 2 (the directed booking) publishes exactly the literal
        // requested time — the bug this section fixes.
        $this->assertSame('15:45', $starts[1]->format('H:i'));
    }

    /**
     * Verdict evidence: if something were adding to the flat pre-start delay
     * (e.g. delay double-counted, or slack incorrectly consumed), some rank's
     * offset from its own undelayed nominal time would exceed the frozen
     * delay. This asserts the upper bound holds for the entire session, which
     * is the structural signature of "working as designed" per the
     * recurrence's own documented reasoning.
     */
    public function test_no_ranks_offset_ever_exceeds_the_frozen_pre_start_delay_when_nobody_overruns(): void
    {
        $flatDelaySeconds = $this->frozenPreStartDelaySeconds();
        $ranks = $this->fullyBookedRanks(self::CAPACITY);

        $starts = $this->calculator->cascadingStartTimes(
            $this->plannedStart,
            self::DURATION_MINUTES,
            $flatDelaySeconds,
            $ranks,
            now: $this->at('15:45'),
        );

        foreach ($starts as $index => $start) {
            $rank = $index + 1;
            $nominalUndelayed = $this->plannedStart->addMinutes(($rank - 1) * self::DURATION_MINUTES);
            $this->assertLessThanOrEqual(
                $flatDelaySeconds,
                $start->getTimestamp() - $nominalUndelayed->getTimestamp(),
                "Rank {$rank} drifted beyond the flat pre-start delay — something is adding lateness beyond §12.3a's seed."
            );
        }
    }

    // --------------------------------------------------- Observation 3

    /**
     * Step 1 quote (`PositionClaimService::claimFirstForwardPosition()`):
     *
     *     if ($placement->nominalTimeFor($position)->lessThan($now)) {
     *         continue;
     *     }
     *
     * — the forward-search guard compares each position's undelayed nominal
     * time against real `$now`, exactly as the directed-claim path's own
     * drift guard does (§8.4a).
     */
    public function test_forward_search_skips_every_elapsed_position_and_claims_the_first_future_one(): void
    {
        // Session is running 4h15m behind; "now" is 12:00, so every position
        // whose undelayed nominal time is before 12:00 must be skipped.
        $result = $this->claimService->claim(
            $this->placement(),
            now: $this->at('12:00'),
            channel: BookingChannel::Daily,
        );

        $this->assertTrue($result->isPlaced());
        // 12:00 falls at elapsed 300 min from 07:00 -> position 21 (07:00+300=12:00,
        // exactly on the boundary, half-open window belongs to that position).
        $this->assertSame(21, $result->position);
        $this->assertSame(21000, $result->sortKey);

        $skippedPosition = 10; // nominal 09:15, well before "now" = 12:00
        $this->assertTrue(
            $this->placement()->nominalTimeFor($skippedPosition)->lessThan($this->at('12:00')),
            'Sanity check that position 10 really is in the past relative to now.'
        );
    }

    /**
     * Steps 2-3: the no-time booking claimed above lands on position 21
     * (nominal 10:15 undelayed). Its Expected Time, run through the exact same
     * cascade as Observation 1, shows the exact same nominal-vs-cascade gap —
     * the frozen pre-start delay, flat, applied identically regardless of
     * which route (directed vs. forward) claimed the position. This confirms
     * Observation 1 and Observation 3 are the same mechanism, not two
     * different behaviors.
     */
    public function test_the_forward_claimed_positions_expected_time_shows_the_identical_flat_gap_as_observation_1(): void
    {
        $flatDelaySeconds = $this->frozenPreStartDelaySeconds();

        $claim = $this->claimService->claim(
            $this->placement(),
            now: $this->at('12:00'),
            channel: BookingChannel::Daily,
        );
        $this->assertSame(21, $claim->position);

        $ranks = $this->fullyBookedRanks(self::CAPACITY);

        $starts = $this->calculator->cascadingStartTimes(
            $this->plannedStart,
            self::DURATION_MINUTES,
            $flatDelaySeconds,
            $ranks,
            now: $this->at('12:00'),
        );

        $nominalUndelayed = $this->plannedStart->addMinutes(($claim->position - 1) * self::DURATION_MINUTES);
        $this->assertSame('12:00', $nominalUndelayed->format('H:i'), '07:00 + 20 x 15min = 12:00 (position 21).');

        $expected = $starts[$claim->position - 1];
        $this->assertSame(
            $flatDelaySeconds,
            $expected->getTimestamp() - $nominalUndelayed->getTimestamp(),
            'The forward-claimed position must show exactly the same flat pre-start offset as the directed booking in Observation 1 — same mechanism, same gap.'
        );
        // 12:00 undelayed + 4h15m = 16:15.
        $this->assertSame('16:15', $expected->format('H:i'));
    }
}

<?php

namespace Tests\Feature\Sessions;

use App\Enums\BookingChannel;
use App\Events\SessionDelayTicked;
use App\Events\SessionQueueRecalculated;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacementBuilder;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Sessions\SessionSchedule;
use App\Services\Visits\VisitStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Diagnostic reproduction for a staff-reported scenario: planned start 07:00,
 * session actually started ~11:15 (a ~4h15m pre-start delay, Spec §12.3a), and
 * a directed-time booking placed after start whose Expected Time lands hours
 * after the literal time requested.
 *
 * These tests exist to *prove* the mechanism from the actual code rather than
 * describe it — see the accompanying diagnostic report for the full analysis.
 */
class DelayedSessionExpectedTimeReproductionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function clinic(): Clinic
    {
        return Clinic::factory()->create(['timezone' => 'Asia/Damascus']);
    }

    private function freezeAt(string $time): void
    {
        Carbon::setTestNow(Carbon::parse(
            Carbon::today('Asia/Damascus')->toDateString().' '.$time,
            'Asia/Damascus',
        ));
    }

    private function clinicDateTime(string $time): Carbon
    {
        return Carbon::parse(
            Carbon::today('Asia/Damascus')->toDateString().' '.$time,
            'Asia/Damascus',
        );
    }

    /** 07:00-19:00, 15-minute slots — 48 positions, enough room for a 3:45 PM directed booking. */
    private function sessionPlannedAt(Clinic $clinic, string $startTime): SessionVisit
    {
        $session = SessionVisit::factory()->forClinic($clinic)->create();

        $session->forceFill([
            'session_date' => Carbon::today('Asia/Damascus')->toDateString(),
            'start_time' => $startTime,
            'end_time' => '23:59:00',
            'consultation_duration_minutes' => 15,
            'status' => 'open',
            // Wide enough that a 15:45 directed booking (position 36 for a
            // 07:00 start with 15-minute slots) is still inside the
            // placement map — the factory default (20) is not.
            'max_patients' => 60,
        ])->save();

        return $session->fresh();
    }

    private function lifecycle(): SessionLifecycleService
    {
        return app(SessionLifecycleService::class);
    }

    private function resolver(): ExpectedTimeResolver
    {
        return app(ExpectedTimeResolver::class);
    }

    /**
     * A new resolver per read, never the container's `scoped` singleton —
     * see this file's Decision A tests for why a memoized instance across a
     * `freezeAt()` jump would hide the live recomputation being tested.
     */
    private function freshResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(
            app(ExpectedTimeCalculator::class),
            app(SessionSchedule::class),
        );
    }

    private function claimService(): PositionClaimService
    {
        return app(PositionClaimService::class);
    }

    private function placementBuilder(): SessionPlacementBuilder
    {
        return app(SessionPlacementBuilder::class);
    }

    // ===================================================================
    // Observation 1 — directed 3:45 PM booking on a session started ~4h15m late
    // ===================================================================

    /**
     * Reproduces the reported shape exactly: planned start 07:00, Start
     * pressed at 11:15 (255 minutes = a clean 5-minute step, so nothing is
     * lost to flooring), then a directed booking for 15:45.
     *
     * **Superseded by Spec v7.5 (D1):** this test originally recorded the
     * defect (15:45 requested, 20:00 published). Placement now uses the
     * delay-adjusted timeline, so the assertions below pin the corrected
     * behaviour; the paragraphs that follow describe the *old* mechanism.
     *
     * Confirms the mechanism precisely (as it was):
     *  - SessionPlacement::positionAt()/nominalTimeFor() mapped 15:45 to its
     *    position using ONLY plannedStart — confirmed by the fact that the
     *    claim below succeeds and lands on the position whose *undelayed*
     *    nominal time is exactly 15:45, even though "now" is 11:15 and the
     *    frozen delay is 4h15m.
     *  - ExpectedTimeCalculator::cascadingStartTimes() calls forRank() for
     *    that position's nominal_slot_time, and forRank() adds the frozen
     *    flatDelaySeconds directly: nominal(rank) = plannedStart + (rank-1)*D
     *    + delaySeconds. With no other appointment ahead of it in the queue
     *    (previousEffectiveFinish stays null), start(rank) = nominal(rank)
     *    unchanged, so the published Expected Time is exactly
     *    requestedTime-mapped-nominal-time + frozen-delay: 15:45 + 4:15 = 20:00.
     *
     * This demonstrates the gap is fully explained by the frozen pre-start
     * delay alone, with **no cascade compounding required** — contrary to the
     * product owner's compounding-through-every-max() framing, the frozen
     * delay is injected directly into every rank's own nominal term by
     * forRank(), not accumulated by walking finish times forward. The
     * conclusion (working as designed) is the same either way; the precise
     * causal path is worth stating accurately for the write-up.
     */
    public function test_a_directed_booking_after_a_4h15m_late_start_is_published_at_the_requested_time(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        // Planned start passes with nobody starting the session.
        $this->freezeAt('11:15:00');
        $this->lifecycle()->start($session->fresh());

        $session = $session->fresh();
        // 255 minutes is an exact multiple of the 5-minute step, so nothing
        // is lost to flooring — an unambiguous reproduction of "started
        // roughly 4h15m late".
        $this->assertSame(255 * 60, $session->accumulated_delay_seconds);

        $placement = $this->placementBuilder()->forSession($session);
        $requestedTime = $this->clinicDateTime('15:45:00');

        $result = $this->claimService()->claim(
            $placement,
            now: Carbon::now()->toImmutable(),
            requestedTime: $requestedTime->toImmutable(),
            channel: BookingChannel::Daily,
        );

        $this->assertTrue($result->isPlaced());

        // Spec §8.4a (v7.5, D1): the typed time is mapped onto the
        // DELAY-ADJUSTED timeline. The claimed position is the one whose
        // published slot starts at 15:45 — position 19, whose planned grid
        // time is only 11:30 — not the planned-grid position at 15:45 (36).
        $this->assertSame(19, $result->position);
        $this->assertTrue($placement->effectiveTimeFor($result->position)->equalTo($requestedTime->toImmutable()));

        // As BookingService stores it: a directed claim keeps the typed time.
        $visit = Visit::factory()->forSession($session)->create([
            'sort_key' => $result->sortKey,
            'queue_number' => $result->position,
            'status' => 'booked',
            'requested_slot_time' => $requestedTime->utc(),
        ]);

        $expected = $this->resolver()->forVisit($visit->fresh());

        // The reported defect is gone: 15:45 requested, 15:45 published —
        // not 20:00.
        $this->assertNotNull($expected);
        $this->assertTrue($expected->equalTo($this->clinicDateTime('15:45:00')->toImmutable()));
    }

    /**
     * A full queue of prior appointments ahead of a later one, each finishing
     * in EXACTLY its nominal duration.
     *
     * **Amended by Spec v9 (§12.3a).** The 4h15m start delay used to be added
     * flat to every appointment, so an appointment booked for 15:45 was shown
     * at 20:00 once the doctor started at 11:15. It now only holds back the
     * *first* appointment and the cascade carries it to whoever that overlaps;
     * an appointment further out keeps its own time. Nothing ahead of this one
     * runs long, so it stays at 15:45.
     */
    public function test_a_later_appointment_keeps_its_time_when_prior_consultations_run_exactly_on_time(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        $this->freezeAt('11:15:00');
        $this->lifecycle()->start($session->fresh());
        $session = $session->fresh();

        // Position 36 is nominally 15:45 (07:00 + 35 * 15min) — created first
        // so it is part of the ranking the whole time.
        $visit = Visit::factory()->forSession($session)->create([
            'sort_key' => 36000,
            'queue_number' => 36,
            'status' => 'booked',
        ]);

        // Fill positions 1-4 (delay-shifted nominal 11:15, 11:30, 11:45,
        // 12:00), each completed via the real status transition at exactly
        // its own nominal-plus-delay finish time — no extra slip. Using
        // VisitStatusService/the frozen clock (rather than hand-written
        // started_at/ended_at columns) keeps every timestamp in the same
        // timezone basis the resolver itself reads back, exactly as
        // DelayAccumulationTest does for its own cascade tests.
        $finishTimes = ['11:30:00', '11:45:00', '12:00:00', '12:15:00'];

        for ($position = 1; $position <= 4; $position++) {
            $current = Visit::factory()->forSession($session)->inProgress()->create([
                'sort_key' => $position * 1000,
                'queue_number' => $position,
            ]);

            $this->freezeAt($finishTimes[$position - 1]);
            app(VisitStatusService::class)->updateStatus($current, 'completed');
        }

        $expected = $this->resolver()->forVisit($visit->fresh());

        $this->assertNotNull($expected);
        // Not 4h15m later: the late start delayed only the appointments it
        // overlapped, and the queue ahead (11:15-12:30) finished long before.
        $this->assertTrue($expected->equalTo($this->clinicDateTime('15:45:00')->toImmutable()));
    }

    /**
     * Contrast case: when a prior consultation genuinely overruns (real slip,
     * not just the frozen seed), the gap grows beyond the frozen delay. This
     * is the one signal that would distinguish "working as designed" from an
     * actual anomaly per Observation 1 step 4 — reproduced here to show what
     * that would look like, confirming the earlier tests are NOT hiding a
     * silent extra source of lateness.
     */
    public function test_the_gap_grows_only_when_a_prior_consultation_genuinely_overruns(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        $this->freezeAt('11:15:00');
        $this->lifecycle()->start($session->fresh());
        $session = $session->fresh();

        // Position 2, nominally 07:15 (undelayed) / 11:30 (delay-shifted) —
        // it is the very next rank, so it inherits the overrun directly.
        $visit = Visit::factory()->forSession($session)->create([
            'sort_key' => 2000,
            'queue_number' => 2,
            'status' => 'booked',
        ]);

        // Position 1 (delay-shifted nominal 11:15-11:30) runs 10 minutes over,
        // finishing at 11:40 instead of 11:30 — genuine extra slip. Completed
        // via the real status transition at the frozen clock, matching
        // DelayAccumulationTest's own cascade tests.
        $first = Visit::factory()->forSession($session)->inProgress()->create([
            'sort_key' => 1000,
            'queue_number' => 1,
        ]);

        $this->freezeAt('11:40:00');
        app(VisitStatusService::class)->updateStatus($first, 'completed');

        $expected = $this->resolver()->forVisit($visit->fresh());

        // 4h15m frozen delay + 10 minutes of genuine overrun = 4h25m past
        // the undelayed nominal 07:15, i.e. 11:40 rather than 11:30.
        $this->assertTrue($expected->equalTo($this->clinicDateTime('11:40:00')->toImmutable()));
    }

    // ===================================================================
    // Observation 2 — live updates during the pre-start window
    // ===================================================================

    /**
     * **Decision A (2026-09-21, product-owner approved) deliberately reverses
     * the behavior this test used to characterize.** Until this date,
     * ExpectedTimeResolver::forVisit() read `accumulated_delay_seconds`
     * straight off the session row — which stays 0 until start() freezes it —
     * so a not-yet-started session's Expected Times sat pinned at their
     * nominal slot times throughout the entire pre-start wait, and the client
     * was expected to combine the nominal time with the session's separately
     * broadcast `delay_minutes` itself. The product owner decided this hid
     * real, growing lateness from the one place staff and patients actually
     * look — the appointment's own Expected Time — so `loadSessionState()`
     * now feeds `SessionDelayService::preStartDelayMinutes()`'s *live* value
     * into the cascade whenever the session is unstarted (see that method's
     * docblock for the full mechanism, including how a directed/gap-inserted
     * rank 1 also sees it, via a virtual rank-0 predecessor, without its own
     * `nominal` ever including Δ).
     *
     * Each read below uses a **fresh** resolver instance, never the
     * container's request-scoped one: that instance memoizes a session's
     * cascade for the rest of the request (by design, for a real HTTP
     * request), and reusing it here would hide the live recomputation this
     * test exists to prove, exactly as PostponementService::freshResolver()'s
     * own docblock explains for the identical reason.
     */
    public function test_expected_time_reflects_live_pre_start_delay(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        $visit = Visit::factory()->forSession($session)->create([
            'sort_key' => 1000,
            'queue_number' => 1,
            'status' => 'booked',
        ]);

        $this->freezeAt('07:00:00');
        $atPlannedStart = $this->freshResolver()->forVisit($visit->fresh());

        $this->freezeAt('11:15:00'); // 4h15m later, still not started
        $fourHoursLater = $this->freshResolver()->forVisit($visit->fresh());

        // floor(4h15m / 5min) * 5min = 255 minutes, the same step §12.3a's
        // frozen seed would use if Start were pressed at this exact instant.
        $this->assertTrue($atPlannedStart->equalTo($this->clinicDateTime('07:00:00')->toImmutable()));
        $this->assertTrue($fourHoursLater->equalTo($this->clinicDateTime('07:00:00')->toImmutable()->addMinutes(255)));
        $this->assertTrue($fourHoursLater->greaterThan($atPlannedStart));
        // The column itself is untouched — still frozen only at Start
        // (§7.6); Decision A changes what is *derived* on read, not what is
        // persisted.
        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * §12.6 (never-earlier) under Decision A: the live pre-start term is
     * monotonic in `now` (SessionDelayService::preStartDelayMinutes() only
     * ever floors a growing elapsed interval), so a later read can never
     * publish an earlier Expected Time than an earlier read did — for an
     * ordinary rank and for a directed/gap-inserted one alike.
     */
    public function test_pre_start_live_delay_never_moves_expected_time_earlier(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        $ordinary = Visit::factory()->forSession($session)->create([
            'sort_key' => 1000,
            'queue_number' => 1,
            'status' => 'booked',
        ]);

        $directed = Visit::factory()->forSession($session)->create([
            'sort_key' => 5000,
            'queue_number' => 5,
            'status' => 'booked',
            'requested_slot_time' => $this->clinicDateTime('08:00:00'),
        ]);

        $samples = ['07:00:00', '07:20:00', '08:07:00', '09:41:00', '11:15:00'];
        $previousOrdinary = null;
        $previousDirected = null;

        foreach ($samples as $time) {
            $this->freezeAt($time);
            $resolver = $this->freshResolver();

            $ordinaryNow = $resolver->forVisit($ordinary->fresh());
            $directedNow = $resolver->forVisit($directed->fresh());

            if ($previousOrdinary !== null) {
                $this->assertFalse($ordinaryNow->lessThan($previousOrdinary));
                $this->assertFalse($directedNow->lessThan($previousDirected));
            }

            $previousOrdinary = $ordinaryNow;
            $previousDirected = $directedNow;
        }
    }

    /**
     * Confirms the exact backend gap named in the investigation brief:
     * `BroadcastLiveDelayTicks::tickPreStartDelays()` broadcasts the bare
     * `SessionDelayTicked` figure only. It never calls
     * `RealtimeNotifier::queueMayHaveShifted()`, so `SessionQueueRecalculated`
     * — the event that actually carries recalculated per-appointment Expected
     * Times — is never dispatched for a session sitting in the pre-start
     * state, no matter how large the accrued delay gets.
     *
     * `tickInProgressOverruns()` is the only path that ever dispatches
     * `SessionQueueRecalculated`, and its own candidate query
     * (`openSessionsWithAnInProgressVisit()`) requires the session to already
     * be started with a currently in_progress visit — structurally excluding
     * the pre-start case.
     *
     * **Known follow-up surfaced by Decision A (2026-09-21), not yet
     * resolved here.** This test still passes exactly as before because
     * `BroadcastLiveDelayTicks` itself was not touched by Decision A — but
     * Decision A now makes the pre-start delay a genuine per-visit
     * `expected_time` change (see `test_expected_time_reflects_live_pre_start_delay`
     * above), which is precisely the kind of change `SessionQueueRecalculated`
     * exists to carry. A connected SSE client will not see a pre-start visit's
     * `expected_time` update live until `tickPreStartDelays()` is also taught
     * to call `RealtimeNotifier::queueMayHaveShifted()` (mirroring
     * `tickInProgressOverruns()`) — a real, separate broadcasting change,
     * intentionally left out of this backend-derivation feature's scope and
     * documented here so it is not lost.
     */
    public function test_pre_start_ticks_never_broadcast_session_queue_recalculated(): void
    {
        Event::fake();

        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        Visit::factory()->forSession($session)->create([
            'sort_key' => 1000,
            'queue_number' => 1,
            'status' => 'booked',
        ]);

        $this->freezeAt('11:15:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertDispatched(SessionDelayTicked::class, function (SessionDelayTicked $event) use ($session) {
            return $event->session->id === $session->id && $event->delayMinutes === 255;
        });
        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }

    // ===================================================================
    // Observation 3 — no-time booking under the same delayed-session conditions
    // ===================================================================

    /**
     * **Amended by Spec v8.1 and v9.** The forward search tests a slot by the
     * time it would be *shown* — `nominal + Δ` — not by the undelayed grid. With
     * the session started 4h15m late and "now" 11:15, position 1 is shown at
     * 07:00 + 4:15 = 11:15, which is not behind now, so it is the first
     * position taken (before: position 18, shown 15:30). The booking is
     * promised that time and keeps it (§12.2b): published 11:15, no gap.
     */
    public function test_a_no_time_booking_under_the_same_delay_is_shown_the_first_slot_still_ahead(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionPlannedAt($clinic, '07:00:00');

        $this->freezeAt('11:15:00');
        $this->lifecycle()->start($session->fresh());
        $session = $session->fresh();

        $placement = $this->placementBuilder()->forSession($session);

        $result = $this->claimService()->claim(
            $placement,
            now: Carbon::now()->toImmutable(),
            requestedTime: null,
            channel: BookingChannel::Daily,
        );

        $this->assertTrue($result->isPlaced());
        $this->assertSame(1, $result->position);
        $this->assertTrue($placement->effectiveTimeFor(1)->equalTo($this->clinicDateTime('11:15:00')->toImmutable()));

        // As BookingService stores it: the time the booking was promised.
        $promised = $this->claimService()->promisedTimeFor($placement, $result);
        $this->assertNotNull($promised);

        $visit = Visit::factory()->forSession($session)->create([
            'sort_key' => $result->sortKey,
            'queue_number' => $result->position,
            'status' => 'booked',
            'requested_slot_time' => $promised->utc(),
        ]);

        $expected = $this->resolver()->forVisit($visit->fresh());

        $this->assertNotNull($expected);
        $this->assertTrue($expected->equalTo($this->clinicDateTime('11:15:00')->toImmutable()));
    }
}

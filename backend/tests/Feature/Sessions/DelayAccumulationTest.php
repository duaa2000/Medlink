<?php

namespace Tests\Feature\Sessions;

use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Visits\VisitStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Throwable;

/**
 * Scheduling Spec §12.3 — the flat delay accumulator, now carrying only
 * pause/resume interruptions (§14.2) and the frozen pre-start seed (§12.3a).
 *
 * **v7 §12.2a (proposed): ordinary consultation slip is no longer accumulated
 * here.** It used to add its overrun straight into `accumulated_delay_seconds`
 * on completion; under the cascading recurrence it is derived on read instead
 * (`ExpectedTimeCalculator::cascadingStartTimes()`), so completing a
 * consultation late never changes this column. The "slip" tests below assert
 * exactly that split: `accumulated_delay_seconds` stays untouched, and the
 * *next* appointment's Expected Time is what actually reflects the overrun.
 */
class DelayAccumulationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function openSession(): SessionVisit
    {
        $session = SessionVisit::factory()->create([
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'consultation_duration_minutes' => 15,
        ]);

        $session->update([
            'session_date' => Carbon::today($session->clinic?->timezone ?: config('app.timezone'))->toDateString(),
        ]);

        return $session->fresh();
    }

    /**
     * As `openSession()`, but with `actual_started_at` set — required by every
     * test below that exercises the cascade via `ExpectedTimeResolver`
     * directly (as opposed to the accumulator/interruption tests above,
     * which never touch the resolver). Spec §12.2b Decision A (2026-09-21)
     * made an unstarted session's pre-Start state a **live** input to every
     * appointment's own Expected Time (see
     * `DelayedSessionExpectedTimeReproductionTest::test_expected_time_reflects_live_pre_start_delay`),
     * which these cascade-focused tests never intended to model — they test
     * §12.2a's recurrence given an already-active session with in-progress
     * and completed visits, a state genuinely reachable in production only
     * after Start (`admitNextEligibleVisit()` requires it). Leaving
     * `actual_started_at` null, as these tests previously did incidentally,
     * would silently exercise Decision A's pre-Start substitution instead of
     * the plain §12.2a recurrence these tests are actually about.
     */
    private function openStartedSession(): SessionVisit
    {
        $session = $this->openSession();

        // Started on time, at the planned start: the start time is an input to
        // the cascade (Spec §12.3a, v9), so it must not depend on the real clock.
        $session->forceFill([
            'actual_started_at' => $this->clinicDateTime($session, (string) $session->start_time)->utc(),
        ])->save();

        return $session->fresh();
    }

    /**
     * Freezes the clock at a clinic-local wall-clock time today.
     *
     * The session's planned start is composed in the *clinic's* timezone
     * (Spec §12.1), so a test that froze the clock in the app default would be
     * comparing times an offset apart and measuring the offset as delay.
     */
    private function freezeClinicTimeAt(SessionVisit $session, string $time): void
    {
        $timezone = $session->clinic?->timezone ?: config('app.timezone');

        Carbon::setTestNow(Carbon::parse(
            Carbon::today($timezone)->toDateString().' '.$time,
            $timezone,
        ));
    }

    private function lifecycle(): SessionLifecycleService
    {
        return app(SessionLifecycleService::class);
    }

    private function visitAt(SessionVisit $session, int $sortKey, int $queueNumber): Visit
    {
        return Visit::factory()->create([
            'clinic_id' => $session->clinic_id,
            'session_visit_id' => $session->id,
            'sort_key' => $sortKey,
            'queue_number' => $queueNumber,
            'status' => 'in_progress',
        ]);
    }

    // ------------------------------------------------------- the accumulator

    public function test_delay_accumulates(): void
    {
        $session = $this->openSession();

        $this->lifecycle()->accumulateDelay($session, 120);
        $this->lifecycle()->accumulateDelay($session->fresh(), 300);

        $this->assertSame(420, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * §12.3: `Δ` is monotonically non-decreasing. This is the guard that makes
     * the never-earlier rule structural rather than aspirational, so it refuses
     * rather than trusting callers to pass sensible numbers.
     */
    public function test_delay_can_never_be_reduced(): void
    {
        $session = $this->openSession();
        $this->lifecycle()->accumulateDelay($session, 600);

        $this->lifecycle()->accumulateDelay($session->fresh(), -300);
        $this->lifecycle()->accumulateDelay($session->fresh(), 0);

        $this->assertSame(600, $session->fresh()->accumulated_delay_seconds);
    }

    // -------------------------------------------------- interruption (§14.2)

    public function test_an_interruption_adds_its_measured_duration(): void
    {
        $session = $this->openSession();

        Carbon::setTestNow(Carbon::parse('2026-08-25 10:00:00'));
        $this->lifecycle()->pause($session);

        Carbon::setTestNow(Carbon::parse('2026-08-25 10:25:00'));
        $this->lifecycle()->resume($session->fresh());

        $this->assertSame(25 * 60, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * Resolving the pause row is what makes "exactly once" true: a second
     * resume finds no open interruption and adds nothing, even though the clock
     * has moved on.
     */
    public function test_a_second_resume_adds_no_further_delay(): void
    {
        $session = $this->openSession();

        Carbon::setTestNow(Carbon::parse('2026-08-25 10:00:00'));
        $this->lifecycle()->pause($session);

        Carbon::setTestNow(Carbon::parse('2026-08-25 10:25:00'));
        $this->lifecycle()->resume($session->fresh());

        Carbon::setTestNow(Carbon::parse('2026-08-25 11:00:00'));
        try {
            $this->lifecycle()->resume($session->fresh());
        } catch (Throwable) {
            // The transition guard is covered elsewhere; only the delay matters here.
        }

        $this->assertSame(25 * 60, $session->fresh()->accumulated_delay_seconds);
    }

    public function test_two_interruptions_each_contribute(): void
    {
        $session = $this->openSession();

        Carbon::setTestNow(Carbon::parse('2026-08-25 10:00:00'));
        $this->lifecycle()->pause($session);
        Carbon::setTestNow(Carbon::parse('2026-08-25 10:10:00'));
        $this->lifecycle()->resume($session->fresh());

        Carbon::setTestNow(Carbon::parse('2026-08-25 11:00:00'));
        $this->lifecycle()->pause($session->fresh());
        Carbon::setTestNow(Carbon::parse('2026-08-25 11:05:00'));
        $this->lifecycle()->resume($session->fresh());

        $this->assertSame(15 * 60, $session->fresh()->accumulated_delay_seconds);
    }

    // ------------------------------------------ slip (§12.2, cascaded §12.2a)

    private function resolver(): ExpectedTimeResolver
    {
        return app(ExpectedTimeResolver::class);
    }

    private function clinicDateTime(SessionVisit $session, string $time): Carbon
    {
        $timezone = $session->clinic?->timezone ?: config('app.timezone');

        return Carbon::parse(substr((string) $session->session_date, 0, 10).' '.$time, $timezone);
    }

    /**
     * v7 §12.2a — a late consultation no longer touches the flat accumulator;
     * it cascades to the very next appointment's own Expected Time instead.
     * Rank 1 is nominally 09:00–09:15; finishing at 09:22 (7 minutes over)
     * pushes rank 2 — nominally 09:15 — to 09:22.
     */
    public function test_a_late_consultation_cascades_to_the_next_appointment(): void
    {
        $session = $this->openStartedSession();
        $first = $this->visitAt($session, 1000, 1);
        $second = $this->visitAt($session, 2000, 2);
        $second->update(['status' => 'booked']);

        $this->freezeClinicTimeAt($session, '09:22:00');
        app(VisitStatusService::class)->updateStatus($first, 'completed');

        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);

        $expected = $this->resolver()->forVisit($second->fresh());

        $this->assertNotNull($expected);
        $this->assertTrue($expected->equalTo($this->clinicDateTime($session, '09:22:00')));
    }

    /** §12.3/§12.2a — a fast consultation cascades nothing; the next slot keeps its nominal time. */
    public function test_a_consultation_finishing_early_cascades_nothing(): void
    {
        $session = $this->openStartedSession();
        $first = $this->visitAt($session, 1000, 1);
        $second = $this->visitAt($session, 2000, 2);
        $second->update(['status' => 'booked']);

        $this->freezeClinicTimeAt($session, '09:08:00');
        app(VisitStatusService::class)->updateStatus($first, 'completed');

        $expected = $this->resolver()->forVisit($second->fresh());

        $this->assertTrue($expected->equalTo($this->clinicDateTime($session, '09:15:00')));
    }

    /**
     * §12.2a's worked example, second row: a later appointment with enough
     * natural slack ahead of it absorbs the incoming lateness completely and
     * does not move — and, per the third row, nothing after it moves either.
     */
    public function test_a_natural_gap_fully_absorbs_the_cascade(): void
    {
        $session = $this->openStartedSession();
        // Position 1 (09:00-09:15) slips 10 minutes, finishing at 09:25.
        $first = $this->visitAt($session, 1000, 1);
        // Position 3 (09:30) has a natural gap ahead of it — position 2 (09:15)
        // was never claimed — so it should absorb the slip entirely.
        $third = $this->visitAt($session, 3000, 3);
        $third->update(['status' => 'booked']);
        // Position 5 (10:00), after the absorbing appointment finishes on
        // time, should not move either.
        $fifth = $this->visitAt($session, 5000, 5);
        $fifth->update(['status' => 'booked']);

        $this->freezeClinicTimeAt($session, '09:25:00');
        app(VisitStatusService::class)->updateStatus($first, 'completed');

        $thirdExpected = $this->resolver()->forVisit($third->fresh());
        $this->assertTrue($thirdExpected->equalTo($this->clinicDateTime($session, '09:30:00')));

        // The absorbing appointment finishes exactly on time.
        $this->freezeClinicTimeAt($session, '09:45:00');
        app(VisitStatusService::class)->updateStatus($third->fresh(), 'completed');

        $fifthExpected = $this->resolver()->forVisit($fifth->fresh());
        $this->assertTrue($fifthExpected->equalTo($this->clinicDateTime($session, '10:00:00')));
    }

    /**
     * v7 §12.2a — a live, still-running overrun is visible before completion,
     * to the exact minute, not only once the consultation is marked complete.
     */
    public function test_a_live_in_progress_overrun_is_visible_before_completion(): void
    {
        $session = $this->openStartedSession();
        $first = $this->visitAt($session, 1000, 1); // in_progress, per visitAt()
        $second = $this->visitAt($session, 2000, 2);
        $second->update(['status' => 'booked']);

        // Rank 1 is still in_progress and already running 6 minutes past its
        // own nominal finish (09:15) — nobody has completed it yet.
        $this->freezeClinicTimeAt($session, '09:21:00');

        $expected = $this->resolver()->forVisit($second->fresh());

        $this->assertTrue($expected->equalTo($this->clinicDateTime($session, '09:21:00')));
    }

    /**
     * A no-show frees clock time but is not a completion, so it cascades
     * nothing and advances nobody (§11, §13).
     */
    public function test_a_no_show_cascades_no_delay(): void
    {
        $session = $this->openSession();
        $this->visitAt($session, 1000, 1);

        $second = $this->visitAt($session, 2000, 2);
        $second->update(['status' => 'booked']);

        $this->freezeClinicTimeAt($session, '11:00:00');
        app(VisitStatusService::class)->updateStatus($second->fresh(), 'no_show');

        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * Until booking creation writes `sort_key`, an appointment has no rank and
     * so no place in the cascade. Inferring one from `queue_number` would make
     * a derived value authoritative for ordering, which §12.7 rule 7 forbids —
     * so it is skipped rather than guessed, and contributes nothing.
     */
    public function test_an_appointment_without_an_ordering_key_contributes_no_slip(): void
    {
        $session = $this->openSession();
        $visit = Visit::factory()->create([
            'clinic_id' => $session->clinic_id,
            'session_visit_id' => $session->id,
            'sort_key' => null,
            'status' => 'in_progress',
        ]);

        $this->freezeClinicTimeAt($session, '23:00:00');
        app(VisitStatusService::class)->updateStatus($visit, 'completed');

        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);
    }
}

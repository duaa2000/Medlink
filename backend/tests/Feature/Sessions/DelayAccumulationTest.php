<?php

namespace Tests\Feature\Sessions;

use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Visits\VisitStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Throwable;

/**
 * Scheduling Spec §12.3 — the delay accumulator, and the two sources that feed
 * it: a consultation overrunning (§12.2) and an external interruption (§14.2).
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

    // ---------------------------------------------------------- slip (§12.2)

    public function test_a_consultation_running_over_adds_its_overrun(): void
    {
        $session = $this->openSession();
        // Rank 1 is assumed to end at 09:15; finishing at 09:22 slips 7 minutes.
        $visit = $this->visitAt($session, 1000, 1);

        $this->freezeClinicTimeAt($session, '09:22:00');
        app(VisitStatusService::class)->updateStatus($visit, 'completed');

        $this->assertSame(7 * 60, $session->fresh()->accumulated_delay_seconds);
    }

    /** §12.3 — a fast consultation adds nothing and pulls nobody forward. */
    public function test_a_consultation_finishing_early_adds_nothing(): void
    {
        $session = $this->openSession();
        $visit = $this->visitAt($session, 1000, 1);

        $this->freezeClinicTimeAt($session, '09:08:00');
        app(VisitStatusService::class)->updateStatus($visit, 'completed');

        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * The defect that made §12.1's slot basis non-negotiable rather than
     * cosmetic.
     *
     * A patient holds the 12:00 slot — position 13 of a 20-position session —
     * with four packed bookings before them. Slip was measured against their
     * *rank*, which is fifth, so the assumed end was 10:15. Seeing them at
     * 12:00 and finishing at 12:15 — exactly on time — recorded **120 minutes**
     * of delay, and `Δ` never decreases (§12.3), so every patient behind them
     * was pushed two hours later by delay that never happened.
     *
     * Measured against the slot the patient was actually given, the same
     * consultation slips nothing.
     */
    public function test_a_consultation_in_its_own_slot_adds_no_delay_however_empty_the_session(): void
    {
        $session = $this->openSession();

        foreach ([1000, 2000, 3000, 4000] as $index => $key) {
            $this->visitAt($session, $key, $index + 1)->update(['status' => 'completed']);
        }

        // Position 13 of 20: 09:00 + 12 x 15min.
        $noon = $this->visitAt($session, 13000, 13);

        $this->freezeClinicTimeAt($session, '12:15:00');
        app(VisitStatusService::class)->updateStatus($noon, 'completed');

        $this->assertSame(0, $session->fresh()->accumulated_delay_seconds);
    }

    /** And a genuine overrun on that same slot is still measured. */
    public function test_a_consultation_overrunning_its_own_slot_still_slips(): void
    {
        $session = $this->openSession();
        $noon = $this->visitAt($session, 13000, 13);

        $this->freezeClinicTimeAt($session, '12:25:00');
        app(VisitStatusService::class)->updateStatus($noon, 'completed');

        $this->assertSame(10 * 60, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * A no-show frees clock time but is not a completion, so it feeds nothing
     * into the accumulator and advances nobody (§11, §13).
     */
    public function test_a_no_show_adds_no_delay(): void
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
     * so no assumed end to measure against. Inferring one from `queue_number`
     * would make a derived value authoritative for ordering, which §12.7 rule 7
     * forbids — so the slip is skipped rather than guessed.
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

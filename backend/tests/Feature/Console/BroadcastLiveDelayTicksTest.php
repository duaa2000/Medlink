<?php

namespace Tests\Feature\Console;

use App\Events\SessionDelayTicked;
use App\Events\SessionQueueRecalculated;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * PATIENT_SSE_DOCS.md §7.2 / STAFF_SSE_DOCS.md §7.4 — the periodic trigger
 * for the pre-start delay (§12.3a) and the cascading model's live
 * in-progress-overrun term (§12.2a), neither of which causes a database write
 * (and therefore a domain event) on its own.
 */
class BroadcastLiveDelayTicksTest extends TestCase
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

    private function sessionStartingAt(Clinic $clinic, string $startTime): SessionVisit
    {
        $session = SessionVisit::factory()->forClinic($clinic)->create();

        $session->forceFill([
            'session_date' => Carbon::today('Asia/Damascus')->toDateString(),
            'start_time' => $startTime,
            'end_time' => '23:59:00',
            'consultation_duration_minutes' => 15,
        ])->save();

        return $session->fresh();
    }

    // --------------------------------------------------------- pre-start delay

    public function test_pre_start_delay_broadcasts_on_a_new_five_minute_step(): void
    {
        Event::fake();

        $session = $this->sessionStartingAt($this->clinic(), '09:00:00');
        $this->freezeAt('09:07:00'); // floors to 5 minutes, Spec §12.3a's own reference case

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertDispatched(SessionDelayTicked::class, function (SessionDelayTicked $event) use ($session) {
            return $event->session->id === $session->id && $event->delayMinutes === 5;
        });
    }

    public function test_pre_start_delay_does_not_broadcast_below_the_first_step(): void
    {
        Event::fake();

        $session = $this->sessionStartingAt($this->clinic(), '09:00:00');
        $this->freezeAt('09:02:00'); // floors to 0

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    public function test_pre_start_delay_does_not_repeat_an_unchanged_step(): void
    {
        $session = $this->sessionStartingAt($this->clinic(), '09:00:00');
        $this->freezeAt('09:07:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::fake();

        // Still within the same 5-9 minute bucket — no new step.
        $this->freezeAt('09:09:00');
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    public function test_pre_start_delay_broadcasts_again_on_the_next_step(): void
    {
        $session = $this->sessionStartingAt($this->clinic(), '09:00:00');
        $this->freezeAt('09:07:00');
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::fake();
        $this->freezeAt('09:11:00'); // crosses into the 10-minute step

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertDispatched(SessionDelayTicked::class, fn (SessionDelayTicked $e) => $e->delayMinutes === 10);
    }

    public function test_pre_start_delay_is_not_ticked_before_the_planned_start(): void
    {
        Event::fake();

        $this->sessionStartingAt($this->clinic(), '09:00:00');
        $this->freezeAt('08:55:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    public function test_pre_start_delay_is_not_ticked_once_the_session_has_started(): void
    {
        Event::fake();

        $session = $this->sessionStartingAt($this->clinic(), '09:00:00');
        $session->forceFill(['actual_started_at' => Carbon::now()])->save();
        $this->freezeAt('09:20:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    public function test_pre_start_delay_is_not_ticked_for_a_completed_or_cancelled_session(): void
    {
        Event::fake();

        // Distinct start times: SessionVisit is natural-keyed on
        // (clinic_id, session_date, start_time) — two sessions for the same
        // clinic on the same day cannot share a start time.
        $clinic = $this->clinic();
        $completed = $this->sessionStartingAt($clinic, '09:00:00');
        $completed->forceFill(['status' => 'completed'])->save();

        $cancelled = $this->sessionStartingAt($clinic, '10:00:00');
        $cancelled->forceFill(['status' => 'cancelled'])->save();

        $this->freezeAt('09:20:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    // --------------------------------------------------------- in-progress overrun

    public function test_an_in_progress_overrun_broadcasts_session_queue_recalculated(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionStartingAt($clinic, '09:00:00');
        // ->utc(): the datetime cast stores the digits the instance shows, and
        // the start time is now an input to the cascade (Spec §12.3a, v9).
        $session->forceFill(['actual_started_at' => Carbon::parse(
            Carbon::today('Asia/Damascus')->toDateString().' 09:00:00', 'Asia/Damascus'
        )->utc()])->save();

        $current = Visit::factory()->forSession($session)->inProgress()->create(['sort_key' => 1000, 'queue_number' => 1]);
        $next = Visit::factory()->forSession($session)->create(['sort_key' => 2000, 'queue_number' => 2]);

        // Prime the cache with the state before the overrun, exactly as the
        // very first tick after start would have.
        $this->freezeAt('09:00:00');
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::fake();

        // Rank 1 is nominally 09:00-09:15; it is now 09:22, 7 minutes over,
        // and still in_progress.
        $this->freezeAt('09:22:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertDispatched(SessionQueueRecalculated::class, function (SessionQueueRecalculated $event) use ($next) {
            $ids = collect($event->changes)->pluck('visit_id')->all();

            return in_array($next->id, $ids, true);
        });
    }

    public function test_an_in_progress_overrun_does_not_repeat_an_unchanged_broadcast(): void
    {
        $clinic = $this->clinic();
        $session = $this->sessionStartingAt($clinic, '09:00:00');
        $session->forceFill(['actual_started_at' => Carbon::parse(
            Carbon::today('Asia/Damascus')->toDateString().' 09:00:00', 'Asia/Damascus'
        )])->save();

        Visit::factory()->forSession($session)->inProgress()->create(['sort_key' => 1000, 'queue_number' => 1]);
        Visit::factory()->forSession($session)->create(['sort_key' => 2000, 'queue_number' => 2]);

        $this->freezeAt('09:22:00');
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::fake();

        // One minute later, still 09:22-equivalent rounding for the same
        // exact-minute term (no further whole minute has passed).
        $this->freezeAt('09:22:30');
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }

    /**
     * Constraint 8 — a pause means no consultation is actually running, so an
     * `in_progress` visit left over from before the pause must not keep
     * generating live broadcasts while the session is paused.
     */
    public function test_no_broadcast_for_an_in_progress_visit_in_a_paused_session(): void
    {
        Event::fake();

        $clinic = $this->clinic();
        $session = $this->sessionStartingAt($clinic, '09:00:00');
        $session->forceFill([
            'status' => 'paused',
            'actual_started_at' => Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' 09:00:00', 'Asia/Damascus'),
        ])->save();

        Visit::factory()->forSession($session)->inProgress()->create(['sort_key' => 1000, 'queue_number' => 1]);
        Visit::factory()->forSession($session)->create(['sort_key' => 2000, 'queue_number' => 2]);

        $this->freezeAt('09:22:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
        Event::assertNotDispatched(SessionDelayTicked::class);
    }

    public function test_no_broadcast_for_a_session_with_no_in_progress_visit(): void
    {
        Event::fake();

        $clinic = $this->clinic();
        $session = $this->sessionStartingAt($clinic, '09:00:00');
        $session->forceFill(['actual_started_at' => Carbon::now()])->save();

        Visit::factory()->forSession($session)->create(['sort_key' => 1000, 'queue_number' => 1]); // still booked

        $this->freezeAt('09:22:00');

        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }

    // ------------------------------------------------------------- concurrency
    //
    // Constraint 4 requires this command never contend for the session row
    // lock booking creation and session start take (Spec §17). A genuine
    // cross-connection lock-contention test was attempted and abandoned: this
    // suite's `RefreshDatabase` wraps every test in an outer, uncommitted
    // transaction on the shared connection, so a second, independent PDO
    // connection cannot see a row created inside that transaction at all —
    // `SELECT ... FOR UPDATE` on it would match zero rows and lock nothing,
    // making the test pass without testing anything (verified by reading
    // `tests/TestCase.php`, which does not override `$connectionsToTransact`,
    // and by how `RefreshDatabase::beginDatabaseTransaction()` works). No
    // existing test in this suite works around that for any other command
    // either. Verified by code inspection instead: `BroadcastLiveDelayTicks`
    // and every method it calls (`RealtimeNotifier::snapshotExpectedTimes()`,
    // `::queueMayHaveShifted()`, `SessionDelayService::preStartDelayMinutes()`)
    // contain no `lockForUpdate()`, `sharedLock()`, or raw `FOR UPDATE` —
    // confirmed by reading each in full before writing this command, and
    // re-confirmable with `grep -rn "lockForUpdate\|sharedLock\|FOR UPDATE"
    // app/Console/Commands/Sessions/BroadcastLiveDelayTicks.php
    // app/Services/Realtime/RealtimeNotifier.php app/Services/Sessions/SessionDelayService.php`.
}

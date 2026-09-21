<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Enums\VisitStatus;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A session completes itself, and only when nothing is left to work **and**
 * the planned end has passed.
 *
 * There is no manual completion. The rule is entirely derived from appointment
 * state and the clock, which removes both the possibility of a staff member
 * closing a day while a patient is still waiting — including a `deferred`
 * patient, who by Scheduling Spec §10 is present in the waiting room expecting
 * to be seen — and the possibility of a day appearing "finished" to a patient
 * before its scheduled end has actually arrived.
 *
 * **Amended 2026-09-20 (Spec §15).** The planned `end_time` previously played
 * no part at all (Spec §15's original text). It now governs one direction
 * only: a session whose work finishes *before* the planned end **waits**
 * rather than completing immediately; a session with work still outstanding
 * *after* the planned end still never auto-closes, exactly as before. Two
 * triggers feed the identical four-condition derivation — the appointment
 * write that makes the last appointment terminal (unchanged in shape), and a
 * new periodic sweep (`sessions:complete-finished`) for the case where every
 * appointment is already terminal before the clock catches up.
 */
class AutomaticSessionCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create(['status' => 'active']);

        $this->withHeader(
            'Authorization',
            'Bearer '.app(ApiTokenService::class)->issueFor($staff, 'auto', '127.0.0.1', ['*'])->accessToken
        );

        return $staff;
    }

    private function setStatus(Visit $visit, string $status): TestResponse
    {
        return $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => $status]);
    }

    /**
     * Freezes the clock at a clinic-local wall-clock time today.
     */
    private function freezeClinicTimeAt(ClinicStaff $staff, string $time): void
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        Carbon::setTestNow(Carbon::parse(
            Carbon::today($timezone)->toDateString().' '.$time,
            $timezone,
        ));
    }

    /**
     * A session dated today (clinic-local) with an explicit `end_time`, so
     * tests can place the planned end before or after whatever moment they
     * freeze the clock at.
     */
    private function sessionEndingAt(ClinicStaff $staff, string $endTime): SessionVisit
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $session->forceFill([
            'session_date' => Carbon::today($timezone)->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => $endTime,
        ])->save();

        return $session->fresh();
    }

    private function runCompletionSweep(): void
    {
        // Via Artisan::call(), not by instantiating CompleteFinishedSessions
        // and calling handle() directly — a Command's I/O (Command::$output)
        // is only wired up by Artisan's own run() machinery, and $this->info()
        // fails against a null output otherwise.
        $this->artisan('sessions:complete-finished')->assertExitCode(0);
    }

    // ------------------------------------------------ the state sets are explicit

    public function test_terminal_and_non_terminal_states_are_defined_and_disjoint(): void
    {
        $nonTerminal = VisitStatus::nonTerminal();
        $terminal = VisitStatus::terminal();

        $this->assertSame(['booked', 'called', 'in_progress', 'deferred'], $nonTerminal);
        $this->assertSame(['completed', 'no_show', 'cancelled'], $terminal);

        $this->assertSame([], array_intersect($nonTerminal, $terminal));

        // Every enum case belongs to exactly one set — a new status cannot be
        // added without deciding which it is.
        $all = array_map(fn (VisitStatus $c) => $c->value, VisitStatus::cases());
        sort($all);
        $union = [...$nonTerminal, ...$terminal];
        sort($union);
        $this->assertSame($all, $union);
    }

    public function test_deferred_is_non_terminal_because_the_patient_is_waiting(): void
    {
        $this->assertTrue(VisitStatus::Deferred->isNonTerminal());
        $this->assertFalse(VisitStatus::Deferred->isTerminal());
    }

    // -------------------------------------------------------- automatic completion

    /**
     * The ordinary case, unchanged in shape: the planned end has already
     * passed by the time the last appointment turns terminal, so the existing
     * appointment-triggered path completes the session immediately, in the
     * same transaction — no sweep needed.
     */
    public function test_completing_the_last_appointment_after_the_planned_end_completes_immediately(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'completed');

        $this->assertSame('completed', $session->fresh()->status);
    }

    /**
     * §15 (amended) — the reversal itself. All work finishes before the
     * planned end: the session waits rather than completing immediately.
     */
    public function test_completing_the_last_appointment_before_the_planned_end_leaves_the_session_open(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '23:59:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'open');

        $this->assertSame('open', $session->fresh()->status);
    }

    /**
     * The session from the previous scenario, once the clock catches up with
     * no further appointment activity: only the periodic sweep can complete
     * it, since nothing appointment-shaped happens at the moment the planned
     * end arrives.
     */
    public function test_the_periodic_sweep_completes_a_session_once_the_clock_catches_up(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '10:30:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->inProgress()->create();
        $this->setStatus($visit, 'completed')->assertOk();
        $this->assertSame('open', $session->fresh()->status, 'Still waiting on the clock.');

        // The clock catches up. Nothing appointment-shaped happens — only the
        // sweep can notice.
        $this->freezeClinicTimeAt($staff, '10:31:00');

        $this->runCompletionSweep();

        $this->assertSame('completed', $session->fresh()->status);
    }

    /**
     * §9/§7.4 — staff may add a walk-in at any time, including while a
     * session is sitting in the "waiting on the clock" state. This must fall
     * out of live recomputation, not a cached "waiting" flag: adding the
     * booking reopens the non-terminal condition immediately, and the sweep
     * must not complete the session while it is pending.
     */
    public function test_a_walk_in_added_while_waiting_on_the_clock_reopens_the_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '10:30:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->inProgress()->create();
        $this->setStatus($visit, 'completed')->assertOk();
        $this->assertSame('open', $session->fresh()->status);

        // The clock catches up, but a new walk-in is added before the sweep
        // runs. Created directly rather than through the booking endpoint,
        // which is exercised elsewhere (StaffBookingTest) — the point here is
        // condition 2 being recomputed live from whatever visits now exist,
        // not the booking-channel machinery that creates one.
        $this->freezeClinicTimeAt($staff, '10:31:00');

        Visit::factory()->forSession($session)->create(); // booked

        $this->runCompletionSweep();

        $this->assertSame(
            'open',
            $session->fresh()->status,
            'A new non-terminal appointment must keep the session open even though the planned end has passed.'
        );
    }

    public function test_a_session_stays_open_while_any_appointment_is_still_waiting(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        Visit::factory()->forSession($session)->create();   // still booked

        $this->setStatus($finished, 'completed')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'open');

        $this->assertSame('open', $session->fresh()->status);
    }

    /**
     * Each non-terminal state must independently hold the session open,
     * regardless of the clock — condition 2 (an outstanding appointment) is
     * checked, and fails, before condition 4 (the planned end) is ever
     * evaluated.
     */
    public function test_no_single_non_terminal_appointment_permits_completion(): void
    {
        foreach (VisitStatus::nonTerminal() as $holdingStatus) {
            $staff = $this->actingAsStaff();
            $session = $this->sessionEndingAt($staff, '09:00:00');
            $this->freezeClinicTimeAt($staff, '10:00:00');

            $finished = Visit::factory()->forSession($session)->inProgress()->create();
            $holder = Visit::factory()->forSession($session)->create();

            // Put the second appointment into the state under test.
            $holder->forceFill(['status' => $holdingStatus])->save();

            $this->setStatus($finished, 'completed')->assertOk();

            $this->assertSame(
                'open',
                $session->fresh()->status,
                "A [{$holdingStatus}] appointment must keep the session open."
            );
        }
    }

    /**
     * Unchanged by this amendment: a session past its planned end with work
     * still outstanding never auto-completes — that half of §15 stands.
     */
    public function test_a_session_past_its_planned_end_is_not_auto_completed_while_work_remains(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '00:01:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        Visit::factory()->forSession($session)->create();

        $this->setStatus($finished, 'completed')->assertOk();

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_a_no_show_is_terminal_and_permits_completion_after_the_planned_end(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        $absent = Visit::factory()->forSession($session)->create();

        $this->setStatus($absent, 'no_show')->assertOk();
        $this->assertSame('open', $session->fresh()->status);

        $this->setStatus($finished, 'completed')->assertOk();
        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_cancelling_the_last_outstanding_appointment_after_the_planned_end_completes_the_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", [
            'cancellation_reason' => 'المريض اعتذر عن الحضور',
        ])
            ->assertOk()
            ->assertJsonPath('data.session.status', 'completed');

        $this->assertSame('completed', $session->fresh()->status);
    }

    /**
     * Eligibility (`open` or `paused`) is unchanged by this amendment: a
     * paused session whose work is done still completes via the ordinary
     * appointment-triggered path once the planned end has passed.
     */
    public function test_a_paused_session_still_completes_when_its_work_is_done_after_the_planned_end(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $session->forceFill(['status' => 'paused'])->save();
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
    }

    /**
     * Deliberate, conservative scope decision for the *new* trigger only: the
     * periodic sweep never sweeps a `paused` session, even one that is
     * otherwise fully eligible (all-terminal, planned end elapsed) — pausing
     * means "temporarily not running," not "finished." Such a session
     * completes the next time it is touched (e.g. on resume), not on a tick.
     */
    public function test_the_periodic_sweep_never_completes_a_paused_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $session->forceFill(['status' => 'paused'])->save();
        Visit::factory()->forSession($session)->completed()->create();
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $this->runCompletionSweep();

        $this->assertSame('paused', $session->fresh()->status);
    }

    public function test_an_empty_session_is_never_completed(): void
    {
        // Nothing to finish, so "no appointments remaining" must not be read as
        // "the day is over" — otherwise every unbooked future session would close.
        // Unaffected by the clock: condition 2 (at least one appointment) is
        // checked before condition 4 (the planned end) either way.
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $this->assertFalse(app(SessionLifecycleService::class)->completeIfFinished($session));
        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_completion_is_idempotent_and_never_reopens_a_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')->assertOk();
        $this->assertSame('completed', $session->fresh()->status);

        $lifecycle = app(SessionLifecycleService::class);

        // A second evaluation is a no-op, not a second write.
        $this->assertFalse($lifecycle->completeIfFinished($session->fresh()));
        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_cancelled_session_is_not_reclassified_as_completed(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->cancelled()->create();
        Visit::factory()->forSession($session)->cancelled()->create();

        $this->assertFalse(app(SessionLifecycleService::class)->completeIfFinished($session));
        $this->assertSame('cancelled', $session->fresh()->status);
    }

    public function test_automatic_completion_renumbers_nobody(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        $first = Visit::factory()->forSession($session)->completed()->create();
        $second = Visit::factory()->forSession($session)->inProgress()->create();

        $numbers = [$first->queue_number, $second->queue_number];

        $this->setStatus($second, 'completed')->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
        $this->assertSame($numbers[0], $first->fresh()->queue_number);
        $this->assertSame($numbers[1], $second->fresh()->queue_number);
    }

    public function test_completion_only_ever_considers_its_own_session(): void
    {
        $staff = $this->actingAsStaff();

        $finishing = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');

        // Distinct dates: UNIQUE(clinic_id, session_date, start_time) forbids two
        // sessions at the same clinic, date and time.
        $other = SessionVisit::factory()->forClinic($staff->clinic)
            ->onDate(Carbon::parse($finishing->session_date)->addWeek()->toDateString())
            ->create();

        $visit = Visit::factory()->forSession($finishing)->inProgress()->create();
        Visit::factory()->forSession($other)->create();

        $this->setStatus($visit, 'completed')->assertOk();

        $this->assertSame('completed', $finishing->fresh()->status);
        $this->assertSame('open', $other->fresh()->status);
    }

    public function test_the_final_appointment_keeps_its_recorded_outcome(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->sessionEndingAt($staff, '09:00:00');
        $this->freezeClinicTimeAt($staff, '10:00:00');
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $response = $this->setStatus($visit, 'completed')->assertOk();

        $response->assertJsonPath('data.visit.status', 'completed')
            ->assertJsonPath('data.session.status', 'completed');

        $fresh = $visit->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->ended_at);
    }
}

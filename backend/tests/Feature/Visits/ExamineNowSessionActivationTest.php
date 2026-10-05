<?php

namespace Tests\Feature\Visits;

use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionAdjustment;
use App\Models\Visit;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Visits\Concerns\BuildsExaminationScenarios;
use Tests\TestCase;

/**
 * "Examine now" in a session that is not running: the server answers with a
 * confirmation to start or resume it, and the confirmed request does that and
 * then examines the patient named — without admitting anyone else first.
 *
 * Contract: STAFF_API_DOCS.md §8.1a (`SESSION_ACTIVATION_REQUIRED`,
 * `confirm_session_activation`).
 */
class ExamineNowSessionActivationTest extends TestCase
{
    use BuildsExaminationScenarios;
    use RefreshDatabase;

    /** A session whose doctor has not been confirmed yet, 20 minutes past its planned start. */
    private function unstarted(string $now = '09:20'): void
    {
        $this->prepareScenario($now, ['actual_started_at' => null]);
    }

    private function paused(): void
    {
        $this->prepareScenario('09:10');
        app(SessionLifecycleService::class)->pause($this->session);

        // Ten minutes of interruption by the time anyone examines.
        Carbon::setTestNow($this->at('09:20'));
        $this->authenticateAs($this->staff);
    }

    // ------------------------------------------------------------ not started

    public function test_an_unstarted_session_asks_for_confirmation_and_changes_nothing(): void
    {
        $this->unstarted();
        $first = $this->visitAt(1);
        $target = $this->visitAt(2);

        $this->examine($target)
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_ACTIVATION_REQUIRED')
            ->assertJsonPath('errors.details.required_action', 'start')
            ->assertJsonPath('errors.details.target_patient.visit_id', $target->id)
            ->assertJsonPath('errors.details.current_patient', null)
            ->assertJsonStructure(['errors' => ['details' => ['planned_start_at']]]);

        $this->assertNull($this->session->fresh()->actual_started_at, 'Nothing is started without confirmation.');
        $this->assertSame('booked', $target->fresh()->status);
        $this->assertSame('booked', $first->fresh()->status);
    }

    public function test_confirming_starts_the_session_and_examines_the_patient_named_not_the_first_in_line(): void
    {
        $this->unstarted();
        $first = $this->visitAt(1);
        $target = $this->visitAt(2);

        $this->examine($target, ['confirm_session_activation' => true])
            ->assertOk()
            ->assertJsonPath('data.visit.id', $target->id)
            ->assertJsonPath('data.visit.status', 'in_progress');

        $session = $this->session->fresh();
        $this->assertNotNull($session->actual_started_at);
        $this->assertSame('open', $session->status);
        $this->assertSame(
            1200,
            $session->accumulated_delay_seconds,
            'The pre-start delay is frozen at the last five-minute step shown: 20 minutes.',
        );

        $this->assertSame('in_progress', $target->fresh()->status);
        $this->assertSame(
            'booked',
            $first->fresh()->status,
            'Start admits the first waiting patient on its own; here the patient named goes in instead.',
        );
        $this->assertSame(1, Visit::query()->where('status', 'in_progress')->count());
    }

    public function test_confirming_for_a_patient_who_goes_ahead_also_releases_their_place(): void
    {
        $this->unstarted();
        $this->visitAt(1);
        $this->visitAt(2);
        $third = $this->visitAt(3);

        $this->examine($third, ['confirm_session_activation' => true])->assertOk();

        $this->assertNotNull($this->session->fresh()->actual_started_at);
        $this->assertNotNull($third->fresh()->place_released_at);
        $this->assertNull($third->fresh()->queue_number);
    }

    public function test_the_session_is_started_exactly_once_and_a_repeat_changes_nothing(): void
    {
        $this->unstarted();
        $target = $this->visitAt(1);
        $other = $this->visitAt(2);

        $this->examine($target, ['confirm_session_activation' => true])->assertOk();
        $startedAt = $this->session->fresh()->actual_started_at;

        // Later, on a session that is already running, the flag is simply not
        // needed and must not rewrite the start (Spec §7.6).
        Carbon::setTestNow($this->at('09:40'));
        $this->patchJson("/api/v1/staff/visits/{$target->id}/status", ['status' => 'completed'])->assertOk();
        $this->assertSame('in_progress', $other->fresh()->status, 'Completing admits the next, as ever.');

        $this->assertEquals($startedAt, $this->session->fresh()->actual_started_at);
    }

    public function test_a_session_before_its_planned_start_cannot_be_started_this_way(): void
    {
        $this->unstarted('08:30');
        $target = $this->visitAt(1);

        foreach ([[], ['confirm_session_activation' => true]] as $body) {
            $this->examine($target, $body)
                ->assertStatus(422)
                ->assertJsonPath('errors.code', 'VALIDATION_FAILED')
                ->assertJsonStructure(['errors' => ['details' => ['planned_start_at']]]);
        }

        $this->assertNull($this->session->fresh()->actual_started_at);
        $this->assertSame('booked', $target->fresh()->status);
    }

    // ----------------------------------------------------------------- paused

    public function test_a_paused_session_asks_for_confirmation_to_resume(): void
    {
        $this->paused();
        $target = $this->visitAt(1);

        $this->examine($target)
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_ACTIVATION_REQUIRED')
            ->assertJsonPath('errors.details.required_action', 'resume');

        $this->assertSame('paused', $this->session->fresh()->status);
        $this->assertSame('booked', $target->fresh()->status);
    }

    public function test_confirming_resumes_the_session_and_adds_the_interruption(): void
    {
        $this->paused();
        $first = $this->visitAt(1);
        $target = $this->visitAt(2);

        $this->examine($target, ['confirm_session_activation' => true])->assertOk();

        $session = $this->session->fresh();
        $this->assertSame('open', $session->status);
        $this->assertSame(600, $session->accumulated_delay_seconds, 'Paused 09:10 to 09:20: ten minutes (Spec §14.2).');
        $this->assertNotNull(SessionAdjustment::query()->where('action', 'pause')->firstOrFail()->resolved_at);

        $this->assertSame('in_progress', $target->fresh()->status);
        $this->assertSame('booked', $first->fresh()->status, 'Resume admits the first waiting patient on its own; not here.');
    }

    public function test_a_paused_session_with_a_patient_in_the_room_names_them_in_the_same_confirmation(): void
    {
        $this->paused();
        $current = $this->visitAt(1, 'in_progress', ['started_at' => $this->at('09:05')->utc()]);
        $target = $this->visitAt(2);

        $this->examine($target)
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_ACTIVATION_REQUIRED')
            ->assertJsonPath('errors.details.current_patient.visit_id', $current->id)
            ->assertJsonPath('errors.details.target_patient.visit_id', $target->id);
    }

    public function test_confirming_both_resumes_ends_the_current_patient_and_examines_the_target(): void
    {
        $this->paused();
        $current = $this->visitAt(1, 'in_progress', ['started_at' => $this->at('09:05')->utc()]);
        $target = $this->visitAt(2);

        $this->examine($target, ['confirm_session_activation' => true, 'confirm_end_current' => true])->assertOk();

        $this->assertSame('open', $this->session->fresh()->status);
        $this->assertSame('completed', $current->fresh()->status);
        $this->assertNotNull($current->fresh()->ended_at);
        $this->assertSame('in_progress', $target->fresh()->status);
        $this->assertSame(1, Visit::query()->where('status', 'in_progress')->count());
    }

    public function test_confirming_only_the_resume_while_someone_is_in_the_room_changes_nothing_at_all(): void
    {
        $this->paused();
        $current = $this->visitAt(1, 'in_progress', ['started_at' => $this->at('09:05')->utc()]);
        $target = $this->visitAt(2);

        $this->examine($target, ['confirm_session_activation' => true])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CURRENT_PATIENT_EXISTS');

        // The whole request is one transaction: the resume is not left behind.
        $this->assertSame('paused', $this->session->fresh()->status);
        $this->assertSame(0, $this->session->fresh()->accumulated_delay_seconds);
        $this->assertNull(SessionAdjustment::query()->where('action', 'pause')->firstOrFail()->resolved_at);
        $this->assertSame('in_progress', $current->fresh()->status);
        $this->assertSame('booked', $target->fresh()->status);
    }

    public function test_a_session_paused_before_it_ever_started_cannot_be_activated_by_examining(): void
    {
        $this->prepareScenario('09:20', ['actual_started_at' => null, 'status' => 'paused']);
        $target = $this->visitAt(1);

        $this->examine($target, ['confirm_session_activation' => true])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE')
            ->assertJsonPath('errors.details.attempted_action', 'examine');

        $this->assertSame('paused', $this->session->fresh()->status);
        $this->assertSame('booked', $target->fresh()->status);
    }

    // ------------------------------------------------------------ closed days

    public function test_a_closed_day_is_refused_even_with_every_confirmation(): void
    {
        foreach (['completed', 'cancelled'] as $status) {
            $this->prepareScenario('09:20', ['status' => $status]);
            $target = $this->visitAt(1);

            $this->examine($target, ['confirm_session_activation' => true, 'confirm_end_current' => true])
                ->assertStatus(409)
                ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE')
                ->assertJsonPath('errors.details.current_status', $status);

            $this->assertSame('booked', $target->fresh()->status);
        }
    }

    public function test_a_finished_appointment_is_refused_as_such_before_the_session_is_considered(): void
    {
        $this->unstarted();
        $done = $this->visitAt(1, 'completed');

        $this->examine($done)->assertStatus(409)->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION');
    }

    // -------------------------------------------------------------- safety

    public function test_the_confirmation_does_not_cross_clinics(): void
    {
        $this->unstarted();
        $target = $this->visitAt(1);
        $outsider = ClinicStaff::factory()->create([
            'clinic_id' => Clinic::factory()->create(['timezone' => self::TIMEZONE])->id,
            'status' => 'active',
        ]);
        $this->authenticateAs($outsider);

        $this->examine($target, ['confirm_session_activation' => true])->assertForbidden();

        $this->assertNull($this->session->fresh()->actual_started_at, 'A foreign request must not start the session.');
        $this->assertSame('booked', $target->fresh()->status);
    }

    public function test_the_flag_must_be_a_boolean(): void
    {
        $this->unstarted();
        $target = $this->visitAt(1);

        $this->examine($target, ['confirm_session_activation' => 'maybe'])->assertStatus(422);

        $this->assertNull($this->session->fresh()->actual_started_at);
    }

    public function test_an_inactive_staff_member_cannot_activate_a_session(): void
    {
        $this->unstarted();
        $target = $this->visitAt(1);
        $this->staff->update(['status' => 'inactive']);

        $this->examine($target, ['confirm_session_activation' => true])->assertStatus(403);

        $this->assertNull($this->session->fresh()->actual_started_at);
    }

    // ---------------------------------------------------------------- events

    public function test_the_realtime_stream_hears_about_the_start_the_patient_and_the_shifted_queue(): void
    {
        $this->unstarted();
        $first = $this->visitAt(1);
        $this->visitAt(2);
        $target = $this->visitAt(3);

        Event::fake([SessionLifecycleChanged::class, VisitChanged::class, SessionQueueRecalculated::class]);

        $this->examine($target, ['confirm_session_activation' => true])->assertOk();

        // The consultation holds the room until 09:35, so p1 (shown 09:20) is pushed.
        Event::assertDispatched(
            SessionQueueRecalculated::class,
            fn (SessionQueueRecalculated $event) => in_array($first->id, array_column($event->changes, 'visit_id'), true)
                && ! in_array($target->id, array_column($event->changes, 'visit_id'), true),
        );

        Event::assertDispatchedTimes(SessionLifecycleChanged::class, 1);
        Event::assertDispatched(
            SessionLifecycleChanged::class,
            fn (SessionLifecycleChanged $event) => $event->transition === 'started'
                && $event->session->actual_started_at !== null,
        );
        Event::assertDispatched(
            VisitChanged::class,
            fn (VisitChanged $event) => $event->visit->id === $target->id
                && $event->changeType === 'status_changed'
                && $event->actor === ['type' => 'staff', 'id' => $this->staff->id],
        );
    }

    public function test_a_refused_request_publishes_nothing(): void
    {
        $this->unstarted();
        $target = $this->visitAt(1);

        Event::fake([SessionLifecycleChanged::class, VisitChanged::class, SessionQueueRecalculated::class]);

        $this->examine($target)->assertStatus(409);

        Event::assertNothingDispatched();
    }

    public function test_resuming_this_way_announces_a_resume_not_a_start(): void
    {
        $this->paused();
        $target = $this->visitAt(1);

        Event::fake([SessionLifecycleChanged::class, VisitChanged::class, SessionQueueRecalculated::class]);

        $this->examine($target, ['confirm_session_activation' => true])->assertOk();

        Event::assertDispatched(
            SessionLifecycleChanged::class,
            fn (SessionLifecycleChanged $event) => $event->transition === 'resumed',
        );
        Event::assertNotDispatched(
            SessionLifecycleChanged::class,
            fn (SessionLifecycleChanged $event) => $event->transition === 'started',
        );
    }

    // -------------------------------------------------- the plain controls stay as they were

    public function test_the_plain_start_still_admits_the_first_waiting_patient(): void
    {
        $this->unstarted();
        $first = $this->visitAt(1);
        $this->visitAt(2);

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/start")->assertOk();

        $this->assertSame('in_progress', $first->fresh()->status);
    }

    public function test_the_plain_resume_still_admits_the_first_waiting_patient(): void
    {
        $this->paused();
        $first = $this->visitAt(1);
        $this->visitAt(2);

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/resume")->assertOk();

        $this->assertSame('in_progress', $first->fresh()->status);
        $this->assertSame(600, $this->session->fresh()->accumulated_delay_seconds);
    }

    public function test_pausing_then_resuming_through_the_controls_round_trips_the_status(): void
    {
        $this->prepareScenario('09:20');

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/pause")
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/resume")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        $this->assertSame('open', $this->session->fresh()->status);
    }

    public function test_a_second_pause_is_refused_rather_than_applied_twice(): void
    {
        $this->prepareScenario('09:20');

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/pause")->assertOk();
        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/pause")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE');

        $this->assertSame(1, SessionAdjustment::query()->where('action', 'pause')->count());
    }
}

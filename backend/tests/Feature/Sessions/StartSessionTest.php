<?php

namespace Tests\Feature\Sessions;

use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §7.6 — Start Today's Appointment Session.
 *
 * The clock is not evidence: until a person confirms the doctor has arrived,
 * patients must not be told examinations began.
 */
class StartSessionTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role = 'secretary'): ClinicStaff
    {
        return ClinicStaff::factory()->create(['role' => $role, 'status' => 'active']);
    }

    /**
     * Issued *after* the clock is frozen, deliberately: access tokens expire an
     * hour from issue, so a token minted at the real time would already be
     * expired once the test moves the clock forward to the session's hour.
     */
    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'start-session-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /**
     * A session for the staff member's own clinic, planned to start today at
     * the given wall-clock time in the clinic's timezone.
     */
    private function sessionFor(ClinicStaff $staff, string $startTime = '09:00:00'): SessionVisit
    {
        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($staff->clinic->timezone ?: config('app.timezone'))->toDateString(),
            'start_time' => $startTime,
            'end_time' => '13:00:00',
            'status' => 'open',
        ]);
    }

    /** Freezes the clinic-local wall clock at `$time` today. */
    private function freezeClinicTimeAt(ClinicStaff $staff, string $time): void
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        Carbon::setTestNow(Carbon::parse(
            Carbon::today($timezone)->toDateString().' '.$time,
            $timezone,
        ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_session_cannot_be_started_before_its_planned_start(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '08:59:59');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'VALIDATION_FAILED');

        $this->assertNull(
            $session->fresh()->actual_started_at,
            'A refused start must leave the session untouched.'
        );
    }

    public function test_a_session_can_be_started_exactly_at_its_planned_start(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:00:00');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
            ->assertOk()
            ->assertJsonPath('data.is_started', true)
            ->assertJsonPath('data.delay_minutes', 0);

        $this->assertNotNull($session->fresh()->actual_started_at);
    }

    /** The approved reference case: 09:00 planned, 09:07 start, delay 5 not 7. */
    public function test_starting_late_freezes_the_delay_at_the_last_step_shown(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:07:00');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
            ->assertOk()
            ->assertJsonPath('data.delay_minutes', 5);

        $this->assertSame(300, $session->fresh()->accumulated_delay_seconds);
    }

    /**
     * Idempotent as a transition, independently of any Idempotency-Key: no key
     * is sent here, and the repeat must still succeed without moving the
     * recorded moment.
     */
    public function test_starting_twice_returns_the_existing_state_and_never_rewrites_the_moment(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:07:00');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")->assertOk();
        $firstStart = $session->fresh()->actual_started_at;

        // Time moves on; a second press must change nothing. The token is
        // re-issued because the clock has passed its expiry, not because the
        // session cares who presses.
        $this->freezeClinicTimeAt($staff, '10:30:00');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
            ->assertOk()
            ->assertJsonPath('data.is_started', true)
            ->assertJsonPath('data.delay_minutes', 5);

        $this->assertEquals($firstStart, $session->fresh()->actual_started_at);
        $this->assertSame(300, $session->fresh()->accumulated_delay_seconds);
    }

    public function test_a_cancelled_session_cannot_be_started(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $session->update(['status' => 'cancelled']);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE');
    }

    public function test_another_clinics_session_cannot_be_started(): void
    {
        $this->authenticate($this->staff());
        $otherClinicSession = SessionVisit::factory()->create(['status' => 'open']);

        $this->postJson("/api/v1/staff/sessions/{$otherClinicSession->id}/start")
            ->assertForbidden();
    }

    public function test_both_staff_roles_may_start_the_day(): void
    {
        foreach (['doctor', 'secretary'] as $role) {
            $staff = $this->staff($role);
            $session = $this->sessionFor($staff);
            $this->freezeClinicTimeAt($staff, '09:30:00');
            $this->authenticate($staff);

            $this->postJson("/api/v1/staff/sessions/{$session->id}/start")
                ->assertOk()
                ->assertJsonPath('data.is_started', true);
        }
    }

    /**
     * §7.6: starting assigns no number and changes none. Nothing about the queue
     * is touched, which is what distinguishes this from the removed queue run.
     */
    public function test_starting_a_session_changes_no_queue_number(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $before = $session->visits()->pluck('queue_number', 'id')->all();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")->assertOk();

        $this->assertSame($before, $session->fresh()->visits()->pluck('queue_number', 'id')->all());
    }

    /** §20.2 F3 — the response must never expose an actor for this action. */
    public function test_the_response_names_no_actor(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:30:00');
        $this->authenticate($staff);

        $response = $this->postJson("/api/v1/staff/sessions/{$session->id}/start")->assertOk();

        $this->assertStringNotContainsString('started_by', $response->getContent());
    }
}

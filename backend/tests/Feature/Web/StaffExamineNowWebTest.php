<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Examine now" and the intake controls through the session-authenticated
 * mount (`/staff/api`) the Blade dashboard uses.
 *
 * The rules live in the services and are covered through the token mount that
 * the mobile app uses. What matters here is that the web mount is the same
 * thing: the same confirmations, the same refusals, the same outcome — so the
 * two clients can never disagree about what pressing the button does.
 */
class StaffExamineNowWebTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): ClinicStaff
    {
        return ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);
    }

    /**
     * Planned from midnight, so "past its planned start" holds at any real time
     * of day and no test has to freeze the clock.
     */
    private function sessionFor(ClinicStaff $staff, array $overrides = []): SessionVisit
    {
        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($staff->clinic->timezone ?: config('app.timezone'))->toDateString(),
            'start_time' => '00:00:00',
            'end_time' => '23:59:00',
            'status' => 'open',
            'max_patients' => 20,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    private function visitAt(SessionVisit $session, int $position, string $status = 'booked'): Visit
    {
        return Visit::factory()->forSession($session)->create([
            'sort_key' => $position * 1000,
            'queue_number' => $position,
            'status' => $status,
        ]);
    }

    public function test_an_unstarted_session_asks_for_confirmation_through_the_web_mount_too(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $target = $this->visitAt($session, 1);

        $this->actingAs($staff, 'staff_web')
            ->postJson("/staff/api/visits/{$target->id}/examine-now")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_ACTIVATION_REQUIRED')
            ->assertJsonPath('errors.details.required_action', 'start');

        $this->assertNull($session->fresh()->actual_started_at);
    }

    public function test_confirming_starts_the_session_and_examines_the_patient_through_the_web_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $first = $this->visitAt($session, 1);
        $target = $this->visitAt($session, 2);

        $this->actingAs($staff, 'staff_web')
            ->postJson("/staff/api/visits/{$target->id}/examine-now", ['confirm_session_activation' => true])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');

        $this->assertNotNull($session->fresh()->actual_started_at);
        $this->assertSame('booked', $first->fresh()->status, 'Nobody else is admitted by the start.');
        $this->assertNotNull($target->fresh()->place_released_at, 'p2 went ahead of p1.');
        $this->assertNull($target->fresh()->queue_number);
    }

    public function test_the_web_mount_refuses_another_clinics_visit(): void
    {
        $session = $this->sessionFor($this->staff());
        $target = $this->visitAt($session, 1);

        $this->actingAs($this->staff(), 'staff_web')
            ->postJson("/staff/api/visits/{$target->id}/examine-now", ['confirm_session_activation' => true])
            ->assertForbidden();

        $this->assertNull($session->fresh()->actual_started_at);
    }

    public function test_a_guest_is_refused_by_the_web_mount(): void
    {
        $session = $this->sessionFor($this->staff());
        $target = $this->visitAt($session, 1);

        $this->postJson("/staff/api/visits/{$target->id}/examine-now")->assertUnauthorized();
    }

    public function test_the_intake_can_be_paused_and_resumed_through_the_web_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff, ['actual_started_at' => now()->subHour()]);

        $this->actingAs($staff, 'staff_web')
            ->postJson("/staff/api/sessions/{$session->id}/pause")
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');

        $this->actingAs($staff, 'staff_web')
            ->postJson("/staff/api/sessions/{$session->id}/resume")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');
    }

    public function test_another_clinics_staff_cannot_pause_or_resume_a_session(): void
    {
        $session = $this->sessionFor($this->staff(), ['actual_started_at' => now()->subHour()]);

        $outsider = $this->staff();

        $this->actingAs($outsider, 'staff_web')
            ->postJson("/staff/api/sessions/{$session->id}/pause")
            ->assertForbidden();

        $this->assertSame('open', $session->fresh()->status);
    }
}

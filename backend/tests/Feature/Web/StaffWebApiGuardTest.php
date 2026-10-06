<?php

namespace Tests\Feature\Web;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Cross-guard isolation for staff/api/* (routes/web/staff-api.php).
 *
 * That group re-mounts the exact same Api\V1\Staff controllers the Sanctum API
 * uses, under auth:staff_web instead of auth:staff. Reusing a controller
 * across two guards is only safe if each guard actually rejects the other's
 * credentials — and tests/Feature/Api/RouteGuardArchitectureTest.php cannot
 * make that assertion here, because it scans the api/* prefix and this group
 * lives outside it. This is the mirror of PatientWebApiGuardTest.
 */
class StaffWebApiGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_staff_session_cookie_reaches_staff_api(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/me')
            ->assertOk()
            ->assertJsonPath('data.id', $staff->id);
    }

    public function test_a_staff_sanctum_bearer_token_does_not_reach_staff_api(): void
    {
        Auth::forgetGuards();

        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'guard-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/staff/api/me')
            ->assertUnauthorized();
    }

    public function test_a_patient_web_session_does_not_reach_staff_api(): void
    {
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $this->actingAs($patient, 'patient_web')
            ->getJson('/staff/api/me')
            ->assertUnauthorized();
    }

    public function test_a_staff_web_session_does_not_reach_the_token_api(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/api/v1/staff/me')
            ->assertUnauthorized();
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/staff/api/me')->assertUnauthorized();
        $this->getJson('/staff/api/schedule-templates')->assertUnauthorized();
        $this->getJson('/staff/api/notifications')->assertUnauthorized();
    }

    public function test_another_clinics_session_is_refused(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $otherSession = SessionVisit::factory()->forClinic(Clinic::factory()->create())->create();

        $response = $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/sessions/'.$otherSession->id.'/visits');

        // The policy denies, so this is 403 or 404 depending on binding order.
        // Either is correct; leaking the row is not.
        $this->assertContains($response->status(), [403, 404]);
    }

    /**
     * Scheduling Spec v12 — the add-patient screen's list of times. The same
     * controller as the Sanctum route, mounted under the session guard.
     */
    public function test_a_staff_session_cookie_reaches_the_available_slots_of_its_own_clinic(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create([
            'session_date' => now($staff->clinic->timezone)->toDateString(),
            'status' => 'open',
            'max_patients' => 6,
        ]);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/sessions/'.$session->id.'/available-slots')
            ->assertOk()
            ->assertJsonPath('data.session_id', $session->id);
    }

    public function test_a_staff_sanctum_bearer_token_does_not_reach_the_web_available_slots(): void
    {
        Auth::forgetGuards();

        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'guard-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/staff/api/sessions/'.$session->id.'/available-slots')
            ->assertUnauthorized();
    }

    public function test_another_clinics_available_slots_are_refused(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $otherSession = SessionVisit::factory()->forClinic(Clinic::factory()->create())->create();

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/sessions/'.$otherSession->id.'/available-slots')
            ->assertForbidden();
    }

    public function test_the_available_slots_need_a_session(): void
    {
        $session = SessionVisit::factory()->create();

        $this->getJson('/staff/api/sessions/'.$session->id.'/available-slots')->assertUnauthorized();
    }

    public function test_another_clinics_settings_are_refused(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $otherClinic = Clinic::factory()->create();

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/clinics/'.$otherClinic->id.'/settings')
            ->assertForbidden();
    }

    /**
     * An inactive staff member holding a live session cookie authorizes
     * nothing — ScopesToClinic checks status as well as clinic.
     */
    public function test_an_inactive_staff_member_is_refused(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'inactive']);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/clinics/'.$staff->clinic_id.'/settings')
            ->assertForbidden();
    }

    /**
     * bootstrap/app.php must envelope errors for this prefix too. Without it a
     * failed AJAX call returns an HTML redirect and every `errors.code` branch
     * in js/staff/api.js silently stops working.
     */
    public function test_errors_use_the_standard_envelope(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $otherClinic = Clinic::factory()->create();

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/clinics/'.$otherClinic->id.'/settings')
            ->assertForbidden()
            ->assertJsonStructure(['success', 'message', 'data', 'errors' => ['code']])
            ->assertJsonPath('success', false);
    }
}

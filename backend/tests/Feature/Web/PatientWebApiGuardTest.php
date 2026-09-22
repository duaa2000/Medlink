<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Cross-guard isolation for patient/api/* (routes/web/patient-api.php).
 *
 * This group re-mounts the exact same Api\V1\Patient controllers the Sanctum
 * API uses, under auth:patient_web instead of auth:patient. Reusing a
 * controller across two guards is only safe if each guard actually rejects
 * the other's credentials — this test is the assertion that RouteGuard
 * ArchitectureTest.php makes for api/* but does not cover, since patient/api/*
 * lives outside the api/* prefix it scans.
 */
class PatientWebApiGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_patient_session_cookie_reaches_patient_api(): void
    {
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $this->actingAs($patient, 'patient_web')
            ->getJson('/patient/api/me')
            ->assertOk()
            ->assertJsonPath('data.id', $patient->id);
    }

    public function test_a_patient_sanctum_bearer_token_does_not_reach_patient_api(): void
    {
        Auth::forgetGuards();

        $patient = Patient::factory()->create(['phone_verified_at' => now()]);
        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'guard-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/patient/api/me')
            ->assertUnauthorized();
    }

    public function test_a_staff_web_session_does_not_reach_patient_api(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/patient/api/me')
            ->assertUnauthorized();
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/patient/api/me')->assertUnauthorized();
        $this->getJson('/patient/api/visits')->assertUnauthorized();
    }

    public function test_a_patient_web_session_can_still_not_reach_another_patients_visit(): void
    {
        $owner = Patient::factory()->create(['phone_verified_at' => now()]);
        $intruder = Patient::factory()->create(['phone_verified_at' => now()]);

        $visit = Visit::factory()->forPatient($owner)->create();

        $this->actingAs($intruder, 'patient_web')
            ->getJson('/patient/api/visits/'.$visit->id)
            ->assertForbidden();
    }
}

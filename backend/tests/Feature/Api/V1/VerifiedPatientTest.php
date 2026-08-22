<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ApiErrorCode;
use App\Http\Responses\ApiResponse;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Covers the `patient.verified` middleware.
 *
 * The route is registered here because Phase 2 adds no real /api/v1 endpoints;
 * the middleware ships now so the Phase 5 patient routes can mount it.
 */
class VerifiedPatientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:patient', 'patient.verified'])
            ->get('api/v1/_test/verified-only', fn () => ApiResponse::success(['ok' => true]));
    }

    private function tokenFor(object $principal): string
    {
        return app(ApiTokenService::class)
            ->issueFor($principal, 'verified-test', '127.0.0.1', ['*'])
            ->accessToken;
    }

    public function test_a_verified_patient_passes(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '+963998880001',
            'phone_verified_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($patient))
            ->getJson('/api/v1/_test/verified-only')
            ->assertOk()
            ->assertJsonPath('data.ok', true);
    }

    public function test_an_unverified_patient_is_rejected_with_a_distinct_code(): void
    {
        // A token can outlive its verification if phone_verified_at is cleared.
        $patient = Patient::factory()->create([
            'phone' => '+963998880002',
            'phone_verified_at' => now(),
        ]);

        $token = $this->tokenFor($patient);

        $patient->forceFill(['phone_verified_at' => null])->save();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/_test/verified-only')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', ApiErrorCode::PHONE_NOT_VERIFIED->value);
    }

    public function test_a_staff_token_cannot_reach_a_patient_verified_route(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        // Rejected by auth:patient before the verification check runs.
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($staff))
            ->getJson('/api/v1/_test/verified-only')
            ->assertUnauthorized();
    }

    public function test_an_anonymous_request_is_rejected(): void
    {
        $this->getJson('/api/v1/_test/verified-only')->assertUnauthorized();
    }
}

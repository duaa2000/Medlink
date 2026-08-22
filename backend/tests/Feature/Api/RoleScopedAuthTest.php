<?php

namespace Tests\Feature\Api;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\User;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Regression suite for the cross-role authentication leak.
 *
 * Two separate paths let the wrong principal through, both now closed:
 *
 *  1. Bearer tokens. Every protected route used `auth:sanctum`, the guard Sanctum
 *     injects with a null provider. Guard::hasValidProvider() short-circuits to
 *     true when the provider is null, so a clinic-staff token was accepted on
 *     GET /api/patient/me and vice versa. Fixed by naming the guard whose
 *     provider each route actually wants.
 *
 *  2. Session cookies. Guard::__invoke() checks config('sanctum.guard') BEFORE
 *     the bearer token, and that branch performs NO provider check at all. With
 *     'web' listed, a signed-in Filament system admin's cookie authenticated
 *     against `auth:patient` and `auth:staff`. Fixed by emptying that config.
 */
class RoleScopedAuthTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Laravel reuses one application instance for every request inside a test,
     * and Sanctum's RequestGuard memoises the user it resolved. Without clearing
     * that between requests, the second call in a test silently reuses the first
     * call's principal — which makes cross-role assertions pass for the wrong
     * reason and hides exactly the bug this suite exists to catch.
     *
     * A real HTTP request always begins with clean guard state; this restores it.
     */
    private function forgetAuthState(): void
    {
        Auth::forgetGuards();
    }

    private function tokenFor(object $principal): string
    {
        return app(ApiTokenService::class)
            ->issueFor($principal, 'role-scope-test', '127.0.0.1', ['*'])
            ->accessToken;
    }

    private function patient(): Patient
    {
        // Let the factory generate the phone: it uses faker's unique() sequence,
        // which cannot collide with the (phone, is_active) unique index.
        return Patient::factory()->create();
    }

    private function staff(): ClinicStaff
    {
        return ClinicStaff::factory()->create(['status' => 'active']);
    }

    public function test_staff_token_is_rejected_on_the_patient_endpoint(): void
    {
        $token = $this->tokenFor($this->staff());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/patient/me')
            ->assertUnauthorized();
    }

    public function test_patient_token_is_rejected_on_the_staff_endpoint(): void
    {
        $token = $this->tokenFor($this->patient());

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/staff/me')
            ->assertUnauthorized();
    }

    public function test_patient_token_still_works_on_the_patient_endpoint(): void
    {
        $patient = $this->patient();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($patient))
            ->getJson('/api/patient/me')
            ->assertOk()
            ->assertJsonPath('id', $patient->id);
    }

    public function test_staff_token_still_works_on_the_staff_endpoint(): void
    {
        $staff = $this->staff();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($staff))
            ->getJson('/api/staff/me')
            ->assertOk()
            ->assertJsonPath('id', $staff->id);
    }

    public function test_a_patient_can_read_the_shared_user_endpoint(): void
    {
        $patient = $this->patient();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($patient))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $patient->id);
    }

    public function test_staff_can_read_the_shared_user_endpoint_and_get_their_own_record(): void
    {
        // Split from the patient case on purpose: with both in one test, a stale
        // memoised guard would return the patient here and the assertion would
        // still look like it passed.
        $staff = $this->staff();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($staff))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $staff->id);
    }

    public function test_a_patient_can_log_themselves_out(): void
    {
        $patient = $this->patient();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($patient))
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully.']);
    }

    public function test_staff_can_log_themselves_out(): void
    {
        $staff = $this->staff();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($staff))
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully.']);
    }

    public function test_requests_without_a_token_are_rejected_everywhere(): void
    {
        // Safe to chain: an unauthenticated guard resolves to null, which is not
        // memoised, so each call re-evaluates.
        $this->getJson('/api/patient/me')->assertUnauthorized();
        $this->getJson('/api/staff/me')->assertUnauthorized();
        $this->getJson('/api/user')->assertUnauthorized();
        $this->postJson('/api/auth/logout')->assertUnauthorized();
    }

    public function test_a_system_admin_web_session_cannot_reach_the_patient_endpoint(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin, 'web')->getJson('/api/patient/me')->assertUnauthorized();
    }

    public function test_a_system_admin_web_session_cannot_reach_the_staff_endpoint(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin, 'web')->getJson('/api/staff/me')->assertUnauthorized();
    }

    public function test_a_system_admin_web_session_cannot_reach_the_shared_user_endpoint(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin, 'web')->getJson('/api/user')->assertUnauthorized();
    }

    public function test_a_revoked_token_stops_working(): void
    {
        $patient = $this->patient();
        $token = $this->tokenFor($patient);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->forgetAuthState();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/patient/me')
            ->assertUnauthorized();
    }
}

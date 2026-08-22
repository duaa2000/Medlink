<?php

namespace Tests\Feature\Api;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\RefreshToken;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Logout must terminate the whole session, not just the access token.
 *
 * The bug this locks down: TokenController::logout() deleted the access token
 * before looking the refresh token up by last_access_token_id. That column is a
 * foreign key declared ON DELETE SET NULL, so the delete blanked it, the lookup
 * matched nothing, and revoked_at stayed NULL — leaving a live refresh token
 * after logout that could mint new access tokens indefinitely.
 *
 * The existing auth suites assert revoked_at directly. These tests assert the
 * property that actually matters to a user: the credential stops working.
 */
class LogoutSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Sanctum's RequestGuard memoises the resolved user, and a test shares one
     * application instance across requests. Any test that authenticates, then
     * makes a second authenticated request, must clear that state or the second
     * request silently reuses the first principal — which would make a
     * "credential no longer works" assertion pass without proving anything.
     */
    private function forgetAuthState(): void
    {
        Auth::forgetGuards();
    }

    public function test_logout_revokes_the_refresh_token_for_a_patient(): void
    {
        $patient = Patient::factory()->create(['phone' => '+963997770001']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'logout-test', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $record = RefreshToken::query()
            ->where('token_hash', hash('sha256', $pair->refreshToken))
            ->firstOrFail();

        $this->assertNotNull($record->revoked_at, 'Logout must revoke the refresh token.');
    }

    public function test_logout_revokes_the_refresh_token_for_staff(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $pair = app(ApiTokenService::class)->issueFor($staff, 'logout-test', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $record = RefreshToken::query()
            ->where('token_hash', hash('sha256', $pair->refreshToken))
            ->firstOrFail();

        $this->assertNotNull($record->revoked_at, 'Logout must revoke the refresh token.');
    }

    public function test_a_refresh_token_cannot_mint_a_new_session_after_logout(): void
    {
        // The security property, stated as the attacker would use it: someone who
        // captured the refresh token must gain nothing once the user logs out.
        $patient = Patient::factory()->create(['phone' => '+963997770003']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'logout-test', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->postJson('/api/auth/refresh', ['refresh_token' => $pair->refreshToken])
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_the_access_token_also_stops_working_after_logout(): void
    {
        $patient = Patient::factory()->create(['phone' => '+963997770004']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'logout-test', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->forgetAuthState();

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->getJson('/api/patient/me')
            ->assertUnauthorized();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_logout_only_ends_the_calling_session(): void
    {
        // Logging out on a phone must not sign the same patient out on a tablet.
        $patient = Patient::factory()->create(['phone' => '+963997770005']);
        $service = app(ApiTokenService::class);

        $phone = $service->issueFor($patient, 'phone', '127.0.0.1', ['*']);
        $tablet = $service->issueFor($patient, 'tablet', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$phone->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->forgetAuthState();

        $this->withHeader('Authorization', 'Bearer '.$tablet->accessToken)
            ->getJson('/api/patient/me')
            ->assertOk();

        $this->assertNull(
            RefreshToken::query()->where('token_hash', hash('sha256', $tablet->refreshToken))->firstOrFail()->revoked_at
        );
    }

    public function test_logout_response_body_is_unchanged(): void
    {
        // Legacy contract: the fix must not alter the payload.
        $patient = Patient::factory()->create(['phone' => '+963997770006']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'logout-test', '127.0.0.1', ['*']);

        $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully.']);
    }
}

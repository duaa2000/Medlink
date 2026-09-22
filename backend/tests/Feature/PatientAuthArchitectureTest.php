<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class PatientAuthArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_api_and_web_guards_are_separate(): void
    {
        $this->assertSame('sanctum', config('auth.guards.patient.driver'));
        $this->assertSame('session', config('auth.guards.patient_web.driver'));
        $this->assertSame('patients', config('auth.guards.patient.provider'));
        $this->assertSame('patients', config('auth.guards.patient_web.provider'));
        $this->assertSame('users', config('auth.guards.web.provider'));
    }

    public function test_patient_web_login_route_exists(): void
    {
        $response = $this->get('/patient/login');

        $response->assertOk();
    }

    public function test_patient_api_me_route_requires_sanctum(): void
    {
        $this->get('/api/patient/me')->assertUnauthorized();
    }

    public function test_new_patient_can_request_otp_and_it_is_hashed(): void
    {
        $response = $this->postJson('/api/patient/auth/request-otp', [
            'phone' => '0900000001',
            'full_name' => 'Test Patient',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('patients', [
            'phone' => '0900000001',
            'full_name' => 'Test Patient',
        ]);

        $patient = Patient::query()->where('phone', '0900000001')->firstOrFail();
        $this->assertNull($patient->phone_verified_at);
        $this->assertDatabaseHas('otp_codes', ['patient_id' => $patient->id]);
        $this->assertNotEquals('123456', OtpCode::query()->where('patient_id', $patient->id)->first()->code_hash);
    }

    public function test_valid_api_otp_returns_sanctum_token_and_patient_is_verified(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000002',
            'phone_verified_at' => null,
        ]);

        $otp = OtpCode::query()->create([
            'patient_id' => $patient->id,
            'code_hash' => bcrypt('123456'),
            'purpose' => 'login',
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'max_attempts' => 5,
        ]);

        $response = $this->postJson('/api/patient/auth/verify-otp', [
            'phone' => '0900000002',
            'code' => '123456',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['message', 'token', 'patient']);
        $this->assertNotNull($response->json('token'));

        $patient->refresh();
        $this->assertNotNull($patient->phone_verified_at);
        $this->assertTrue($patient->isVerified());
    }

    public function test_web_session_auth_uses_patient_web_guard_without_api_token(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000003',
            'phone_verified_at' => null,
        ]);

        $otp = OtpCode::query()->create([
            'patient_id' => $patient->id,
            'code_hash' => bcrypt('654321'),
            'purpose' => 'login',
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'max_attempts' => 5,
        ]);

        $response = $this->from('/patient/login')->post('/patient/login/verify-otp', [
            'phone' => '0900000003',
            'code' => '654321',
        ]);

        $response->assertRedirect('/patient/dashboard');
        $this->assertTrue(Auth::guard('patient_web')->check());
        $this->assertSame($patient->id, Auth::guard('patient_web')->id());
    }

    /**
     * `patient_web` gets a ~20-day sliding "remember me" cookie
     * (config/auth.php `remember_ttl_days`), unlike `staff_web` which is
     * deliberately excluded — see ClinicStaffAuthArchitectureTest.
     */
    public function test_patient_web_login_sets_a_remember_cookie_with_the_configured_ttl(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000007',
            'phone_verified_at' => null,
        ]);

        OtpCode::query()->create([
            'patient_id' => $patient->id,
            'code_hash' => bcrypt('111222'),
            'purpose' => 'login',
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'max_attempts' => 5,
        ]);

        $response = $this->from('/patient/login')->post('/patient/login/verify-otp', [
            'phone' => '0900000007',
            'code' => '111222',
        ]);

        $response->assertRedirect('/patient/dashboard');

        $recallerName = Auth::guard('patient_web')->getRecallerName();
        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === $recallerName);

        $this->assertNotNull($cookie, 'Expected a remember-me cookie to be queued on patient web login.');

        $expectedDays = (int) config('auth.remember_ttl_days', 20);
        $daysUntilExpiry = (($cookie->getExpiresTime() ?: 0) - now()->timestamp) / 86400;

        $this->assertEqualsWithDelta($expectedDays, $daysUntilExpiry, 0.1);
    }

    public function test_patient_otp_verification_returns_access_and_refresh_tokens_and_persists_hash(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000004',
            'phone_verified_at' => null,
        ]);

        OtpCode::query()->create([
            'patient_id' => $patient->id,
            'code_hash' => bcrypt('222222'),
            'purpose' => 'login',
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
            'max_attempts' => 5,
        ]);

        $response = $this->postJson('/api/patient/auth/verify-otp', [
            'phone' => '0900000004',
            'code' => '222222',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'message',
                'token_type',
                'access_token',
                'refresh_token',
                'expires_in',
                'refresh_expires_in',
                'patient',
            ])
            ->assertJsonPath('token_type', 'Bearer');

        $this->assertNotNull($response->json('access_token'));
        $this->assertNotNull($response->json('refresh_token'));
        $this->assertDatabaseHas('refresh_tokens', ['tokenable_type' => Patient::class, 'tokenable_id' => $patient->id]);

        $record = \App\Models\RefreshToken::query()->where('tokenable_id', $patient->id)->firstOrFail();
        $this->assertNotSame($response->json('refresh_token'), $record->token_hash);
        $this->assertSame(hash('sha256', $response->json('refresh_token')), $record->token_hash);
    }

    public function test_refresh_endpoint_rotates_tokens_and_revokes_previous_refresh(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000005',
            'phone_verified_at' => now(),
        ]);

        $service = app(\App\Services\Auth\ApiTokenService::class);
        $pair = $service->issueFor($patient, 'flutter-test', '127.0.0.1', ['*']);

        $response = $this->postJson('/api/auth/refresh', ['refresh_token' => $pair->refreshToken]);

        $response->assertOk()
            ->assertJsonStructure([
                'message',
                'token_type',
                'access_token',
                'refresh_token',
                'expires_in',
                'refresh_expires_in',
            ]);

        $oldRecord = \App\Models\RefreshToken::query()->where('token_hash', hash('sha256', $pair->refreshToken))->first();
        $this->assertNotNull($oldRecord);
        $this->assertNotNull($oldRecord->revoked_at);
        $this->assertNotSame($pair->refreshToken, $response->json('refresh_token'));

        $newRecord = \App\Models\RefreshToken::query()->where('tokenable_id', $patient->id)->latest('id')->first();
        $this->assertNotNull($newRecord);
        $this->assertNotSame(hash('sha256', $pair->refreshToken), $newRecord->token_hash);
    }

    public function test_logout_revokes_current_access_and_refresh_tokens(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '0900000006',
            'phone_verified_at' => now(),
        ]);

        $service = app(\App\Services\Auth\ApiTokenService::class);
        $tokenPair = $service->issueFor($patient, 'flutter-logout', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$tokenPair->accessToken)
            ->postJson('/api/auth/logout');

        $response->assertOk();
        $this->assertDatabaseHas('refresh_tokens', ['tokenable_type' => Patient::class, 'tokenable_id' => $patient->id]);
        $this->assertNotNull(\App\Models\RefreshToken::query()->where('tokenable_id', $patient->id)->first()->revoked_at);
    }
}

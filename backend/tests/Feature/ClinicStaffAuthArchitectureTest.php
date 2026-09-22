<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\RefreshToken;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClinicStaffAuthArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_api_and_web_guards_are_separate(): void
    {
        $this->assertSame('sanctum', config('auth.guards.staff.driver'));
        $this->assertSame('session', config('auth.guards.staff_web.driver'));
        $this->assertSame('staff', config('auth.guards.staff.provider'));
        $this->assertSame('staff', config('auth.guards.staff_web.provider'));
    }

    public function test_staff_web_login_route_exists(): void
    {
        $this->get('/staff/login')->assertOk();
    }

    public function test_staff_api_me_route_requires_sanctum(): void
    {
        $this->get('/api/staff/me')->assertUnauthorized();
    }

    public function test_secretary_role_can_login_via_api_and_receive_token_pair(): void
    {
        $staff = ClinicStaff::factory()->create([
            'role' => 'secretary',
            'phone' => '0911111111',
            'password' => Hash::make('secret-pass'),
        ]);

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0911111111',
            'password' => 'secret-pass',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'message', 'token_type', 'access_token', 'refresh_token', 'expires_in', 'refresh_expires_in', 'staff',
            ])
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('staff.id', $staff->id);
    }

    public function test_doctor_role_can_login_via_api_and_receive_token_pair(): void
    {
        ClinicStaff::factory()->create([
            'role' => 'doctor',
            'phone' => '0922222222',
            'password' => Hash::make('secret-pass'),
        ]);

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0922222222',
            'password' => 'secret-pass',
        ]);

        $response->assertOk()->assertJsonPath('token_type', 'Bearer');
    }

    public function test_login_fails_with_wrong_password_generic_message(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0933333333',
            'password' => Hash::make('correct-pass'),
        ]);

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0933333333',
            'password' => 'wrong-pass',
        ]);

        $response->assertStatus(422)->assertJsonPath('errors.phone.0', 'بيانات الدخول غير صحيحة.');
        $response->assertJsonMissingPath('access_token');
        $this->assertStringNotContainsString('correct-pass', $response->getContent());
    }

    public function test_login_fails_for_nonexistent_phone_with_same_generic_message(): void
    {
        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0999999999',
            'password' => 'whatever',
        ]);

        $response->assertStatus(422)->assertJsonPath('errors.phone.0', 'بيانات الدخول غير صحيحة.');
    }

    public function test_login_fails_for_inactive_status_staff(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0944444444',
            'password' => Hash::make('secret-pass'),
            'status' => 'inactive',
        ]);

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0944444444',
            'password' => 'secret-pass',
        ]);

        $response->assertStatus(422)->assertJsonPath('errors.phone.0', 'بيانات الدخول غير صحيحة.');
    }

    public function test_login_fails_for_soft_deleted_staff(): void
    {
        $staff = ClinicStaff::factory()->create([
            'phone' => '0955555555',
            'password' => Hash::make('secret-pass'),
        ]);
        $staff->delete();

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0955555555',
            'password' => 'secret-pass',
        ]);

        $response->assertStatus(422)->assertJsonPath('errors.phone.0', 'بيانات الدخول غير صحيحة.');
    }

    public function test_login_matches_correct_account_when_phone_shared_across_clinics(): void
    {
        $clinicA = Clinic::factory()->create();
        $clinicB = Clinic::factory()->create();

        $staffA = ClinicStaff::factory()->create([
            'clinic_id' => $clinicA->id,
            'doctor_id' => $clinicA->doctor_id,
            'phone' => '0966666666',
            'password' => Hash::make('pass-a'),
        ]);
        $staffB = ClinicStaff::factory()->create([
            'clinic_id' => $clinicB->id,
            'doctor_id' => $clinicB->doctor_id,
            'phone' => '0966666666',
            'password' => Hash::make('pass-b'),
        ]);

        $responseA = $this->postJson('/api/staff/auth/login', ['phone' => '0966666666', 'password' => 'pass-a']);
        $responseA->assertOk()->assertJsonPath('staff.id', $staffA->id);

        $responseB = $this->postJson('/api/staff/auth/login', ['phone' => '0966666666', 'password' => 'pass-b']);
        $responseB->assertOk()->assertJsonPath('staff.id', $staffB->id);
    }

    public function test_cross_clinic_token_resolves_to_its_own_clinic_only(): void
    {
        $clinicA = Clinic::factory()->create();
        $staffA = ClinicStaff::factory()->create([
            'clinic_id' => $clinicA->id,
            'doctor_id' => $clinicA->doctor_id,
        ]);

        $tokenPair = app(ApiTokenService::class)->issueFor($staffA, 'test-device', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$tokenPair->accessToken)
            ->getJson('/api/staff/me');

        $response->assertOk()->assertJsonPath('clinic_id', $clinicA->id);
    }

    public function test_staff_api_token_refresh_works_via_existing_token_controller(): void
    {
        $staff = ClinicStaff::factory()->create();
        $pair = app(ApiTokenService::class)->issueFor($staff, 'test-device', '127.0.0.1', ['*']);

        $response = $this->postJson('/api/auth/refresh', ['refresh_token' => $pair->refreshToken]);

        $response->assertOk()->assertJsonStructure([
            'message', 'token_type', 'access_token', 'refresh_token', 'expires_in', 'refresh_expires_in',
        ]);
        $this->assertNotSame($pair->refreshToken, $response->json('refresh_token'));
    }

    public function test_staff_logout_revokes_access_and_refresh_token(): void
    {
        $staff = ClinicStaff::factory()->create();
        $tokenPair = app(ApiTokenService::class)->issueFor($staff, 'test-device', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$tokenPair->accessToken)
            ->postJson('/api/auth/logout');

        $response->assertOk();
        $this->assertNotNull(
            RefreshToken::query()->where('tokenable_id', $staff->id)->where('tokenable_type', ClinicStaff::class)->first()->revoked_at
        );
    }

    public function test_staff_web_session_login_sets_staff_web_guard(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0977777777',
            'password' => Hash::make('secret-pass'),
        ]);

        $response = $this->from('/staff/login')->post('/staff/login', [
            'phone' => '0977777777',
            'password' => 'secret-pass',
        ]);

        $response->assertRedirect('/staff/dashboard');
        $this->assertTrue(Auth::guard('staff_web')->check());
        $this->assertFalse(Auth::guard('patient_web')->check());
    }

    /**
     * Deliberate exclusion: clinic staff sign in from shared clinic
     * workstations, so `staff_web` never gets the ~20-day "remember me"
     * cookie that `web` and `patient_web` get (config/auth.php
     * `remember_ttl_days`). A regression here would leave the next employee
     * on a shared machine signed in as the previous one.
     */
    public function test_staff_web_login_never_sets_a_remember_cookie(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0999111222',
            'password' => Hash::make('secret-pass'),
        ]);

        $response = $this->from('/staff/login')->post('/staff/login', [
            'phone' => '0999111222',
            'password' => 'secret-pass',
        ]);

        $response->assertRedirect('/staff/dashboard');

        $recallerName = Auth::guard('staff_web')->getRecallerName();
        $cookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === $recallerName);

        $this->assertNull($cookie, 'Staff web login must never set a persistent remember-me cookie.');
    }

    public function test_staff_web_logout_invalidates_session(): void
    {
        $staff = ClinicStaff::factory()->create();
        Auth::guard('staff_web')->login($staff);

        $response = $this->post('/staff/logout');

        $response->assertRedirect('/staff/login');
        $this->assertFalse(Auth::guard('staff_web')->check());
    }

    public function test_login_rate_limited_after_repeated_bad_attempts(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0988888888',
            'password' => Hash::make('correct-pass'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/staff/auth/login', [
                'phone' => '0988888888',
                'password' => 'wrong-pass',
            ])->assertStatus(422);
        }

        $this->postJson('/api/staff/auth/login', [
            'phone' => '0988888888',
            'password' => 'wrong-pass',
        ])->assertStatus(429);
    }

    public function test_clinic_staff_serialization_never_includes_password(): void
    {
        $staff = ClinicStaff::factory()->create();

        $this->assertArrayNotHasKey('password', $staff->toArray());
    }
}

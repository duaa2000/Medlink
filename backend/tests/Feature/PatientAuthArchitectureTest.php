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
            'phone' => '+966500000001',
            'full_name' => 'Test Patient',
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('patients', [
            'phone' => '+966500000001',
            'full_name' => 'Test Patient',
        ]);

        $patient = Patient::query()->where('phone', '+966500000001')->firstOrFail();
        $this->assertNull($patient->phone_verified_at);
        $this->assertDatabaseHas('otp_codes', ['patient_id' => $patient->id]);
        $this->assertNotEquals('123456', OtpCode::query()->where('patient_id', $patient->id)->first()->code_hash);
    }

    public function test_valid_api_otp_returns_sanctum_token_and_patient_is_verified(): void
    {
        $patient = Patient::factory()->create([
            'phone' => '+966500000002',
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
            'phone' => '+966500000002',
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
            'phone' => '+966500000003',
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
            'phone' => '+966500000003',
            'code' => '654321',
        ]);

        $response->assertRedirect('/patient/dashboard');
        $this->assertTrue(Auth::guard('patient_web')->check());
        $this->assertSame($patient->id, Auth::guard('patient_web')->id());
    }
}

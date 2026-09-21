<?php

namespace Tests\Feature\Validation;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Boundary coverage for App\Rules\SyrianMobileNumber across every entry point
 * that writes to a phone-identity column (patients.phone, clinic_staff.phone):
 * RequestOtpRequest, VerifyOtpRequest, StoreSessionVisitRequest, StaffLoginRequest.
 */
class SyrianMobileNumberValidationTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR_MESSAGE = 'رقم الهاتف غير صحيح، يجب أن يكون رقم سوري فعال.';

    public static function invalidPhoneProvider(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'too_short' => ['091234567'], // 9 digits
            'too_long' => ['09123456789'], // 11 digits
            'wrong_prefix' => ['0812345678'],
            'wrong_prefix_no_zero' => ['9312345678'],
            'international_plus' => ['+963912345678'],
            'contains_spaces' => ['0912 345 678'],
            'contains_dashes' => ['0912-345-678'],
            'contains_letters' => ['0912a45678'],
        ];
    }

    // ------------------------------------------------------------- RequestOtpRequest

    public function test_request_otp_accepts_a_valid_syrian_mobile_number(): void
    {
        $this->postJson('/api/patient/auth/request-otp', [
            'phone' => '0912345678',
            'full_name' => 'Test Patient',
        ])->assertOk();
    }

    /** @dataProvider invalidPhoneProvider */
    public function test_request_otp_rejects_invalid_phone_values(?string $phone): void
    {
        $response = $this->postJson('/api/patient/auth/request-otp', [
            'phone' => $phone,
            'full_name' => 'Test Patient',
        ]);

        $response->assertStatus(422);

        if ($phone === null || $phone === '') {
            return; // "required" fires first for empty/missing values.
        }

        $this->assertSame(self::ERROR_MESSAGE, $response->json('errors.phone.0'));
    }

    // -------------------------------------------------------------- VerifyOtpRequest

    /** @dataProvider invalidPhoneProvider */
    public function test_verify_otp_independently_rejects_a_malformed_phone(?string $phone): void
    {
        // Deliberately skips RequestOtpRequest to prove VerifyOtpRequest enforces
        // the rule on its own boundary rather than trusting an earlier check.
        $response = $this->postJson('/api/patient/auth/verify-otp', [
            'phone' => $phone,
            'code' => '123456',
        ]);

        $response->assertStatus(422);

        if ($phone === null || $phone === '') {
            return;
        }

        $this->assertSame(self::ERROR_MESSAGE, $response->json('errors.phone.0'));
    }

    // ------------------------------------------------------- StoreSessionVisitRequest

    private function staffSession(): array
    {
        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'standard_appointment_duration_minutes' => 15,
        ]);

        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $session = SessionVisit::factory()->create([
            'clinic_id' => $clinic->id,
            'session_date' => Carbon::today($clinic->timezone ?: config('app.timezone'))->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 8,
            'consultation_duration_minutes' => 15,
        ]);

        Auth::forgetGuards();
        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'phone-validation-test', '127.0.0.1', ['*'])
            ->accessToken;
        $this->withHeader('Authorization', 'Bearer '.$token);

        return [$staff, $session];
    }

    public function test_staff_visit_creation_accepts_a_valid_syrian_mobile_number(): void
    {
        [, $session] = $this->staffSession();

        $this->withHeader('Idempotency-Key', 'valid-phone-key')
            ->postJson("/api/v1/staff/sessions/{$session->id}/visits", [
                'phone' => '0912345678',
                'attendee_name' => 'Test Patient',
            ])->assertCreated();
    }

    /** @dataProvider invalidPhoneProvider */
    public function test_staff_visit_creation_rejects_invalid_phone_values(?string $phone): void
    {
        [, $session] = $this->staffSession();

        $response = $this->withHeader('Idempotency-Key', 'invalid-phone-key')
            ->postJson("/api/v1/staff/sessions/{$session->id}/visits", [
                'phone' => $phone,
                'attendee_name' => 'Test Patient',
            ]);

        $response->assertStatus(422);

        if ($phone === null || $phone === '') {
            return;
        }

        $this->assertSame(self::ERROR_MESSAGE, $response->json('errors.phone.0'));
    }

    // ------------------------------------------------------------- StaffLoginRequest

    public function test_staff_login_accepts_a_valid_syrian_mobile_number(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0912345678',
            'password' => Hash::make('secret-pass'),
            'status' => 'active',
        ]);

        $this->postJson('/api/staff/auth/login', [
            'phone' => '0912345678',
            'password' => 'secret-pass',
        ])->assertOk();
    }

    /** @dataProvider invalidPhoneProvider */
    public function test_staff_login_rejects_invalid_phone_values(?string $phone): void
    {
        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => $phone,
            'password' => 'secret-pass',
        ]);

        $response->assertStatus(422);

        if ($phone === null || $phone === '') {
            return;
        }

        $this->assertSame(self::ERROR_MESSAGE, $response->json('errors.phone.0'));
    }
}

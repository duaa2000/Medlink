<?php

namespace Tests\Feature\Api;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * THE BACKWARD-COMPATIBILITY LOCK.
 *
 * The eight pre-existing /api/* authentication endpoints predate the /api/v1
 * envelope. Flutter code in production and two committed documents
 * (docs/API_patient _login_Documentation.md, docs/API_staff_clinic_login_DOCS)
 * describe their exact flat payloads.
 *
 * These assertions are intentionally strict about key sets, including the
 * duplicated `token` key that mirrors `access_token`. If a change to the API
 * layer alters any of them, this suite fails rather than silently shipping a
 * breaking change to mobile clients.
 *
 * Do not "tidy" anything here to match the new envelope. The duplication and the
 * mixed Arabic/English messages are the contract.
 */
class LegacyAuthContractTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_KEYS = [
        'message',
        'token_type',
        'access_token',
        'token',
        'expires_in',
        'refresh_token',
        'refresh_expires_in',
    ];

    public function test_request_otp_returns_exactly_its_three_keys(): void
    {
        $response = $this->postJson('/api/patient/auth/request-otp', [
            'phone' => '+963991110001',
            'full_name' => 'Test Patient',
        ]);

        $response->assertOk();

        $this->assertSame(
            ['message', 'is_new_registration', 'debug_otp'],
            array_keys($response->json()),
        );
        $this->assertTrue($response->json('is_new_registration'));
        $this->assertArrayNotHasKey('success', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_verify_otp_returns_token_pair_plus_patient_and_keeps_duplicated_token_key(): void
    {
        $requested = $this->postJson('/api/patient/auth/request-otp', [
            'phone' => '+963991110002',
            'full_name' => 'Test Patient',
        ])->assertOk();

        $response = $this->postJson('/api/patient/auth/verify-otp', [
            'phone' => '+963991110002',
            'code' => $requested->json('debug_otp'),
        ]);

        $response->assertOk();

        $this->assertSame([...self::TOKEN_KEYS, 'patient'], array_keys($response->json()));
        $this->assertSame('Bearer', $response->json('token_type'));

        // `token` is retained for older mobile builds and must stay identical.
        $this->assertSame($response->json('access_token'), $response->json('token'));

        $this->assertNotNull($response->json('patient.id'));
        $this->assertArrayNotHasKey('success', $response->json());
    }

    public function test_staff_login_returns_token_pair_plus_staff_without_password(): void
    {
        $staff = ClinicStaff::factory()->create([
            'phone' => '0933445566',
            'status' => 'active',
        ]);

        $response = $this->postJson('/api/staff/auth/login', [
            'phone' => '0933445566',
            'password' => 'password',
        ]);

        $response->assertOk();

        $this->assertSame([...self::TOKEN_KEYS, 'staff'], array_keys($response->json()));
        $this->assertSame($staff->id, $response->json('staff.id'));
        $this->assertSame($response->json('access_token'), $response->json('token'));
        $this->assertStringNotContainsString('password', $response->getContent());
    }

    public function test_refresh_returns_exactly_its_seven_keys(): void
    {
        $patient = Patient::factory()->create(['phone' => '+963991110003']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'contract-test', '127.0.0.1', ['*']);

        $response = $this->postJson('/api/auth/refresh', ['refresh_token' => $pair->refreshToken]);

        $response->assertOk();
        $this->assertSame(self::TOKEN_KEYS, array_keys($response->json()));
        $this->assertSame('Token refreshed successfully.', $response->json('message'));
    }

    public function test_refresh_failure_returns_stock_unauthenticated_payload(): void
    {
        $response = $this->postJson('/api/auth/refresh', [
            'refresh_token' => str_repeat('a', 128),
        ]);

        $response->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_legacy_validation_failure_stays_stock_laravel(): void
    {
        $response = $this->postJson('/api/auth/refresh', ['refresh_token' => 'too-short']);

        $response->assertStatus(422);

        // Stock shape: {"message": ..., "errors": {...}} — no envelope keys.
        $this->assertSame(['message', 'errors'], array_keys($response->json()));
        $this->assertArrayHasKey('refresh_token', $response->json('errors'));
        $this->assertArrayNotHasKey('success', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_patient_me_returns_a_flat_model_with_no_data_wrapper(): void
    {
        $patient = Patient::factory()->create(['phone' => '+963991110004']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'contract-test', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->getJson('/api/patient/me');

        $response->assertOk()
            ->assertJsonPath('id', $patient->id)
            ->assertJsonPath('phone', '+963991110004');

        $this->assertArrayNotHasKey('data', $response->json());
        $this->assertArrayNotHasKey('success', $response->json());
    }

    public function test_staff_me_returns_a_flat_model_without_password(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $pair = app(ApiTokenService::class)->issueFor($staff, 'contract-test', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->getJson('/api/staff/me');

        $response->assertOk()->assertJsonPath('id', $staff->id);

        $this->assertArrayNotHasKey('data', $response->json());
        $this->assertArrayNotHasKey('password', $response->json());
    }

    public function test_logout_returns_only_a_message(): void
    {
        $patient = Patient::factory()->create(['phone' => '+963991110005']);
        $pair = app(ApiTokenService::class)->issueFor($patient, 'contract-test', '127.0.0.1', ['*']);

        $response = $this->withHeader('Authorization', 'Bearer '.$pair->accessToken)
            ->postJson('/api/auth/logout');

        $response->assertOk()->assertExactJson(['message' => 'Logged out successfully.']);
    }

    public function test_unauthenticated_legacy_request_returns_stock_message(): void
    {
        $this->getJson('/api/patient/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);
    }
}

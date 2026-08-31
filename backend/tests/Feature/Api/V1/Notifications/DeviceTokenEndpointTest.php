<?php

namespace Tests\Feature\Api\V1\Notifications;

use App\Enums\DevicePlatform;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.5 — the two device-token registration
 * endpoints, their guard boundaries, and the idempotency the plan relies on
 * when it tells clients to re-register on every launch (§5.1).
 */
class DeviceTokenEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsPatient(?Patient $patient = null): Patient
    {
        Auth::forgetGuards();

        $patient ??= Patient::factory()->create();

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'device-token-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
    }

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'device-token-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    public function test_patient_can_register_a_device_token(): void
    {
        $patient = $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'fcm-token-patient',
            'platform' => 'android',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('device_tokens', [
            'token' => 'fcm-token-patient',
            'owner_type' => 'patient',
            'owner_id' => $patient->id,
            'platform' => 'android',
        ]);
    }

    public function test_staff_can_register_a_device_token(): void
    {
        $staff = $this->actingAsStaff();

        $this->postJson('/api/v1/staff/device-tokens', [
            'token' => 'fcm-token-staff',
            'platform' => 'ios',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('device_tokens', [
            'token' => 'fcm-token-staff',
            'owner_type' => 'clinic_staff',
            'owner_id' => $staff->id,
            'platform' => 'ios',
        ]);
    }

    /**
     * The response must not echo the token back (§3.5 — it stays out of client
     * logs and proxy traces).
     */
    public function test_response_does_not_echo_the_token_back(): void
    {
        $this->actingAsPatient();

        $response = $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'secret-fcm-token',
            'platform' => 'web',
        ])->assertOk();

        $this->assertStringNotContainsString('secret-fcm-token', $response->getContent());
    }

    /**
     * §5.1 tells the client to register on every launch and on every refresh
     * callback, so repeat registration must converge on one row.
     */
    public function test_registering_the_same_token_twice_updates_rather_than_duplicates(): void
    {
        $patient = $this->actingAsPatient();

        $payload = ['token' => 'repeat-token', 'platform' => 'android'];

        $this->postJson('/api/v1/patient/device-tokens', $payload)->assertOk();
        $this->postJson('/api/v1/patient/device-tokens', $payload)->assertOk();

        $this->assertSame(1, DeviceToken::query()->where('token', 'repeat-token')->count());
        $this->assertSame(1, $patient->deviceTokens()->count());
    }

    /**
     * A token identifies a device installation, not a person: the same value
     * arriving under a new owner means the device changed hands, and the old
     * owner must stop being reachable there (§3.5).
     */
    public function test_a_token_reregistered_by_another_patient_is_reassigned(): void
    {
        $first = $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'shared-device',
            'platform' => 'android',
        ])->assertOk();

        $second = $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'shared-device',
            'platform' => 'android',
        ])->assertOk();

        $this->assertSame(1, DeviceToken::query()->where('token', 'shared-device')->count());
        $this->assertSame(0, $first->deviceTokens()->count());
        $this->assertSame(1, $second->deviceTokens()->count());
    }

    public function test_platform_must_be_one_of_the_allowlisted_values(): void
    {
        $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'some-token',
            'platform' => 'blackberry',
        ])->assertStatus(422);

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_token_is_required(): void
    {
        $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'platform' => 'android',
        ])->assertStatus(422);
    }

    /**
     * A 512-character token is accepted rather than silently truncated — a
     * truncated token looks stored but can never receive a message.
     */
    public function test_a_long_token_is_stored_intact(): void
    {
        $this->actingAsPatient();

        $long = Str::random(512);

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => $long,
            'platform' => 'android',
        ])->assertOk();

        $this->assertDatabaseHas('device_tokens', ['token' => $long]);
    }

    public function test_unauthenticated_request_cannot_register_a_patient_token(): void
    {
        Auth::forgetGuards();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'anon-token',
            'platform' => 'android',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_unauthenticated_request_cannot_register_a_staff_token(): void
    {
        Auth::forgetGuards();

        $this->postJson('/api/v1/staff/device-tokens', [
            'token' => 'anon-token',
            'platform' => 'android',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_a_patient_token_cannot_register_on_the_staff_endpoint(): void
    {
        $this->actingAsPatient();

        $this->postJson('/api/v1/staff/device-tokens', [
            'token' => 'wrong-guard',
            'platform' => 'android',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    public function test_a_staff_token_cannot_register_on_the_patient_endpoint(): void
    {
        $this->actingAsStaff();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'wrong-guard',
            'platform' => 'android',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('device_tokens', 0);
    }

    /**
     * The security property behind §3.5's "scoped to the authenticated owner":
     * the request has no field naming an owner, so a caller cannot register a
     * token against another staff member or another clinic even by trying.
     */
    public function test_registration_ignores_any_owner_supplied_by_the_client(): void
    {
        $caller = $this->actingAsStaff();
        $otherClinicStaff = ClinicStaff::factory()->create();

        $this->assertNotSame($caller->clinic_id, $otherClinicStaff->clinic_id);

        $this->postJson('/api/v1/staff/device-tokens', [
            'token' => 'injected-owner',
            'platform' => 'android',
            'owner_id' => $otherClinicStaff->id,
            'owner_type' => 'clinic_staff',
            'clinic_id' => $otherClinicStaff->clinic_id,
        ])->assertOk();

        $this->assertDatabaseHas('device_tokens', [
            'token' => 'injected-owner',
            'owner_id' => $caller->id,
        ]);
        $this->assertSame(0, $otherClinicStaff->deviceTokens()->count());
    }

    public function test_platform_is_cast_back_to_the_enum(): void
    {
        $patient = $this->actingAsPatient();

        $this->postJson('/api/v1/patient/device-tokens', [
            'token' => 'enum-token',
            'platform' => 'web',
        ])->assertOk();

        $this->assertSame(
            DevicePlatform::Web,
            $patient->deviceTokens()->sole()->platform,
        );
    }
}

<?php

namespace Tests\Feature\Api\V1\Patient;

use App\Models\Clinic;
use App\Models\Notification;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * /api/v1/patient/notifications — mobile-token counterpart of
 * patient/api/notifications (see Tests\Feature\Web\PatientNotificationsTest).
 * Same guard-agnostic NotificationController::index, exercised here through
 * the Sanctum-token guard instead of the session guard, to close the parity
 * gap where mobile previously had no route to this controller at all.
 */
class PatientNotificationsApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsPatient(?Patient $patient = null): Patient
    {
        Auth::forgetGuards();

        $patient ??= Patient::factory()->create(['phone_verified_at' => now()]);

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'patient-notifications-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
    }

    private function notificationFor(Patient $patient, string $dedupeKey): Notification
    {
        return Notification::create([
            'clinic_id' => Clinic::factory()->create()->id,
            'patient_id' => $patient->id,
            'purpose' => 'booking_confirmation',
            'channel' => 'fcm',
            'status' => 'sent',
            'sent_at' => now(),
            'dedupe_key' => $dedupeKey,
            'requested_at' => now(),
        ]);
    }

    public function test_a_patient_sees_only_their_own_notifications(): void
    {
        $patient = $this->actingAsPatient();
        $other = Patient::factory()->create(['phone_verified_at' => now()]);

        $mine = $this->notificationFor($patient, 'mobile-mine-1');
        $this->notificationFor($other, 'mobile-other-1');

        $response = $this->getJson('/api/v1/patient/notifications')->assertOk();

        $ids = collect($response->json('data.items'))->pluck('id');
        $this->assertEquals([$mine->id], $ids->all());
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/patient/notifications')->assertUnauthorized();
    }
}

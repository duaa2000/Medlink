<?php

namespace Tests\Feature\Web;

use App\Models\Clinic;
use App\Models\Notification;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * patient/api/notifications — read-only history for the authenticated
 * patient. Notification has no polymorphic recipient (a direct patient_id
 * FK, per app/Models/Notification.php), so the only thing worth guarding is
 * that a patient never sees another patient's rows.
 */
class PatientNotificationsTest extends TestCase
{
    use RefreshDatabase;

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
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);
        $other = Patient::factory()->create(['phone_verified_at' => now()]);

        $mine = $this->notificationFor($patient, 'mine-1');
        $this->notificationFor($other, 'other-1');

        $response = $this->actingAs($patient, 'patient_web')
            ->getJson('/patient/api/notifications')
            ->assertOk();

        $ids = collect($response->json('data.items'))->pluck('id');
        $this->assertEquals([$mine->id], $ids->all());
    }

    public function test_the_label_is_derived_from_purpose(): void
    {
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);
        $this->notificationFor($patient, 'label-check');

        $this->actingAs($patient, 'patient_web')
            ->getJson('/patient/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.items.0.label', 'تأكيد حجز موعد');
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/patient/api/notifications')->assertUnauthorized();
    }
}

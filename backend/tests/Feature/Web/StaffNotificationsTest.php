<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A staff member's own notification history.
 *
 * The row is a delivery record, not a message: no title or body is ever
 * persisted (NOTIFICATION_SYSTEM_PLAN.md §5.1), so the endpoint's whole
 * contract is "these are yours, and here is a label derived from each
 * purpose". There is no read state anywhere in the schema, so there is
 * nothing here about unread counts.
 */
class StaffNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function notificationFor(ClinicStaff $staff, string $purpose): Notification
    {
        return Notification::query()->create([
            'clinic_id' => $staff->clinic_id,
            'patient_id' => null,
            'clinic_staff_id' => $staff->id,
            'purpose' => $purpose,
            'channel' => 'fcm',
            'status' => 'sent',
            'sent_at' => now(),
            'requested_at' => now(),
            'dedupe_key' => $purpose.'-'.$staff->id.'-'.uniqid(),
        ]);
    }

    public function test_a_staff_member_sees_their_own_notifications(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $this->notificationFor($staff, 'staff_capacity_reached');

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.purpose', 'staff_capacity_reached')
            ->assertJsonPath('data.items.0.label', 'اكتملت السعة المخططة');
    }

    public function test_another_staff_members_notifications_are_not_visible(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $colleague = ClinicStaff::factory()->create([
            'status' => 'active',
            'clinic_id' => $staff->clinic_id,
            'doctor_id' => $staff->doctor_id,
        ]);

        $this->notificationFor($colleague, 'staff_session_not_started');

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    /**
     * The two recipient columns are exclusive, so a patient's row must not
     * surface here even though it belongs to the same clinic.
     */
    public function test_a_patients_notification_is_not_visible_to_staff(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        Notification::query()->create([
            'clinic_id' => $staff->clinic_id,
            'patient_id' => $patient->id,
            'clinic_staff_id' => null,
            'purpose' => 'booking_confirmation',
            'channel' => 'fcm',
            'status' => 'sent',
            'sent_at' => now(),
            'requested_at' => now(),
            'dedupe_key' => 'patient-'.$patient->id,
        ]);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/notifications')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    /**
     * All four staff purposes must resolve to Arabic copy. Before this change
     * the label map held patient purposes only, so every one of these rendered
     * its raw enum value in the panel.
     */
    public function test_every_staff_purpose_has_a_label(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $purposes = [
            'staff_patient_cancelled',
            'staff_consultation_open',
            'staff_session_not_started',
            'staff_capacity_reached',
        ];

        foreach ($purposes as $purpose) {
            $this->notificationFor($staff, $purpose);
        }

        $response = $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/notifications')
            ->assertOk();

        foreach ($response->json('data.items') as $item) {
            $this->assertNotSame(
                $item['purpose'],
                $item['label'],
                'Purpose '.$item['purpose'].' fell through to its raw enum value.'
            );
        }
    }

    public function test_the_same_endpoint_is_reachable_with_a_token(): void
    {
        // The Flutter app reads the identical endpoint under auth:staff, so
        // the two clients never diverge on notification history.
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $this->notificationFor($staff, 'staff_consultation_open');

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'notifications-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/staff/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');
    }
}

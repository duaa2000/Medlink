<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Jobs\SendFcmNotification;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Staff correcting a mistyped phone (and optionally the attendee name) on one
 * visit from the appointments/queue screen.
 *
 * Two situations, per the product decision this feature implements:
 *
 *  - Case A: the corrected phone matches nobody else — the patient record
 *    already attached to the visit is simply corrected in place.
 *  - Case B: the corrected phone matches a different, existing active
 *    patient with prior history — only this one visit is relinked to that
 *    patient's own clinic-scoped record, never a merge of histories, and
 *    never applied without an explicit confirmed second call.
 */
class VisitIdentityCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'identity-correction-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    private function url(Visit $visit): string
    {
        return "/api/v1/staff/visits/{$visit->id}/correct-identity";
    }

    public function test_an_unmatched_phone_corrects_the_patient_in_place(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $typo = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($typo)->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertOk();

        $this->assertSame('0922222222', $typo->fresh()->phone);
        $this->assertSame(
            $typo->id,
            $visit->fresh()->clinicPatient->patient_id,
            'Case A never relinks the visit — the same patient record is corrected.'
        );
    }

    public function test_case_a_never_sends_a_notification(): void
    {
        Queue::fake();

        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $typo = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($typo)->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])->assertOk();

        $this->assertSame(0, Notification::query()->count());
    }

    public function test_a_matching_existing_patient_requires_confirmation_first(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create();

        $existing = Patient::factory()->create(['phone' => '0933333333', 'full_name' => 'محمد سالم']);

        $response = $this->postJson($this->url($visit), ['phone' => '0933333333'])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_RELINK_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.existing_patient.id', $existing->id);

        $this->assertSame(
            $wronglyLinked->id,
            $visit->fresh()->clinicPatient->patient_id,
            'Never relinked on the first submit.'
        );
    }

    public function test_confirmed_relink_switches_the_visit_and_notifies_the_wrongly_linked_patient(): void
    {
        Queue::fake();

        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create([
            'queue_number' => 4,
            'sort_key' => 4000,
            'is_over_capacity' => true,
        ]);

        $existing = Patient::factory()->create(['phone' => '0933333333']);

        $this->postJson($this->url($visit), [
            'phone' => '0933333333',
            'confirm_relink' => true,
        ])->assertOk();

        $fresh = $visit->fresh();
        $this->assertSame($existing->id, $fresh->clinicPatient->patient_id);

        // Never touched by the relink.
        $this->assertSame(4, $fresh->queue_number);
        $this->assertSame(4000, $fresh->sort_key);
        $this->assertTrue((bool) $fresh->is_over_capacity);

        // Neither patient record is renamed, merged, or deleted.
        $this->assertNotSoftDeleted($wronglyLinked);
        $this->assertSame('0911111111', $wronglyLinked->fresh()->phone);

        $notification = Notification::query()->where('purpose', 'identity_correction')->sole();
        $this->assertSame($wronglyLinked->id, $notification->patient_id, 'Notified: the one taken away from, not the one linked to.');

        Queue::assertPushed(SendFcmNotification::class);
    }

    /**
     * The queued job (SendFcmNotificationJobTest) already covers "no device
     * token" as a delivery outcome recorded against the notification row —
     * this asserts the relink itself never depends on or fails over it: the
     * dispatch is fire-and-forget, so a patient who has never registered a
     * device still gets a fully successful correction.
     */
    public function test_relink_succeeds_even_when_the_notified_patient_has_no_device_token(): void
    {
        Queue::fake();

        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create();

        $existing = Patient::factory()->create(['phone' => '0933333333']);

        $this->postJson($this->url($visit), [
            'phone' => '0933333333',
            'confirm_relink' => true,
        ])->assertOk();

        $this->assertSame($existing->id, $visit->fresh()->clinicPatient->patient_id);
    }

    public function test_relink_is_rejected_when_the_target_already_has_an_active_visit_in_the_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create();

        $existing = Patient::factory()->create(['phone' => '0933333333']);
        Visit::factory()->forSession($session)->forPatient($existing)->create();

        $response = $this->postJson($this->url($visit), [
            'phone' => '0933333333',
            'confirm_relink' => true,
        ])->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_RELINK_TARGET_ALREADY_BOOKED');

        $this->assertSame(
            $wronglyLinked->id,
            $visit->fresh()->clinicPatient->patient_id,
            'Rejected outright — nothing about the visit changes.'
        );
    }

    public function test_correcting_the_phone_to_the_patients_own_current_phone_is_a_no_op(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $patient = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        $this->postJson($this->url($visit), ['phone' => '0911111111'])->assertOk();

        $this->assertSame($patient->id, $visit->fresh()->clinicPatient->patient_id);
    }

    public function test_a_cross_clinic_correction_is_forbidden(): void
    {
        $this->actingAsStaff();
        $foreignSession = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($foreignSession)->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertForbidden();

        $this->assertSame(
            $visit->clinic_patient_id,
            $visit->fresh()->clinic_patient_id,
            'A denied request must change nothing.'
        );
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $session = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertUnauthorized();
    }

    // -------------------------------------------------------- eligibility

    private function assertBlockedAndUnchanged(Visit $visit, ClinicStaff $staff, string $detailsKey, string $detailsValue): void
    {
        $originalClinicPatientId = $visit->clinic_patient_id;

        $response = $this->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_CORRECTION_NOT_ALLOWED')
            ->assertJsonPath('errors.details.'.$detailsKey, $detailsValue);

        $this->assertSame(
            $originalClinicPatientId,
            $visit->fresh()->clinic_patient_id,
            'A blocked correction must change nothing.'
        );
    }

    public function test_a_completed_visit_cannot_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->completed()->create();

        $this->assertBlockedAndUnchanged($visit, $staff, 'status', 'completed');
    }

    public function test_a_no_show_visit_cannot_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->noShow()->create();

        $this->assertBlockedAndUnchanged($visit, $staff, 'status', 'no_show');
    }

    public function test_a_cancelled_visit_cannot_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->cancelled()->create();

        $this->assertBlockedAndUnchanged($visit, $staff, 'status', 'cancelled');
    }

    /**
     * Deliberately not merely terminal: correcting a patient's identity
     * mid-consultation has nothing left to serve either.
     */
    public function test_an_in_progress_visit_cannot_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->assertBlockedAndUnchanged($visit, $staff, 'status', 'in_progress');
    }

    public function test_a_booked_visit_can_still_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create(['status' => 'booked']);

        $this->postJson($this->url($visit), ['phone' => '0922222222'])->assertOk();
    }

    public function test_a_called_visit_can_still_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->called()->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])->assertOk();
    }

    /**
     * `deferred` means *late* (Scheduling Spec §10) — the patient is
     * present and waiting, so a correction still applies.
     */
    public function test_a_deferred_visit_can_still_be_corrected(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->deferred()->create();

        $this->postJson($this->url($visit), ['phone' => '0922222222'])->assertOk();
    }

    /**
     * Blocked regardless of the visit's own (otherwise eligible) status,
     * once the session it belongs to has itself closed out.
     */
    public function test_correction_is_blocked_when_the_session_has_completed(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->completed()->create();
        $visit = Visit::factory()->forSession($session)->create(['status' => 'booked']);

        $this->assertBlockedAndUnchanged($visit, $staff, 'session_status', 'completed');
    }

    public function test_correction_is_blocked_when_the_session_has_been_cancelled(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->cancelled()->create();
        $visit = Visit::factory()->forSession($session)->create(['status' => 'booked']);

        $this->assertBlockedAndUnchanged($visit, $staff, 'session_status', 'cancelled');
    }
}

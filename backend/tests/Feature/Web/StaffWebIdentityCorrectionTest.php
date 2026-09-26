<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The correct-identity flow (STAFF_API_DOCS.md §8.3), exercised through the
 * session-authenticated mount the Blade dashboard's new row action calls,
 * rather than the Sanctum-token one — same shape as StaffWebQueueFlowTest:
 * proving the re-mount changes nothing about the domain behaviour, which
 * tests/Feature/Api/V1/Staff/VisitIdentityCorrectionTest.php already covers
 * in full against the token-authenticated route.
 */
class StaffWebIdentityCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): ClinicStaff
    {
        return ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);
    }

    private function sessionFor(ClinicStaff $staff): SessionVisit
    {
        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($staff->clinic->timezone ?: config('app.timezone'))->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 20,
        ]);
    }

    private function url(Visit $visit): string
    {
        return '/staff/api/visits/'.$visit->id.'/correct-identity';
    }

    public function test_an_unmatched_phone_corrects_the_patient_through_the_web_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);

        $typo = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($typo)->create();

        $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertOk()
            ->assertJsonPath('data.visit.patient.phone', '0922222222');

        $this->assertSame('0922222222', $typo->fresh()->phone);
        $this->assertSame(
            $typo->id,
            $visit->fresh()->clinicPatient->patient_id,
            'Case A never relinks the visit.'
        );
    }

    /**
     * The two-step exchange, end to end: the first call describes the match
     * and changes nothing; only the confirmed retry performs the relink.
     */
    public function test_the_confirmation_exchange_relinks_only_once_confirmed(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create();

        $existing = Patient::factory()->create(['phone' => '0933333333', 'full_name' => 'رنا العلي']);

        $first = $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0933333333'])
            ->assertStatus(409);

        $first->assertJsonPath('errors.code', 'IDENTITY_RELINK_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.existing_patient.id', $existing->id)
            ->assertJsonPath('errors.details.existing_patient.name', 'رنا العلي');

        $this->assertSame(
            $wronglyLinked->id,
            $visit->fresh()->clinicPatient->patient_id,
            'The first, unconfirmed call must change nothing.'
        );

        $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0933333333', 'confirm_relink' => true])
            ->assertOk()
            ->assertJsonPath('data.visit.patient.id', $existing->id);

        $this->assertSame($existing->id, $visit->fresh()->clinicPatient->patient_id);
    }

    /**
     * The duplicate-visit rejection: the target already holds another active
     * appointment in this session, so the relink is refused outright, with
     * no silent workaround — staff must resolve it manually elsewhere.
     */
    public function test_a_relink_onto_an_already_booked_patient_is_rejected(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);

        $wronglyLinked = Patient::factory()->create(['phone' => '0911111111']);
        $visit = Visit::factory()->forSession($session)->forPatient($wronglyLinked)->create();

        $existing = Patient::factory()->create(['phone' => '0933333333']);
        Visit::factory()->forSession($session)->forPatient($existing)->create();

        $response = $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0933333333', 'confirm_relink' => true])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_RELINK_TARGET_ALREADY_BOOKED')
            ->assertJsonPath(
                'message',
                'هذا المريض لديه بالفعل موعد فعّال في هذه الجلسة، ولا يمكن ربط موعد آخر بحسابه.'
            );

        $this->assertSame(
            $wronglyLinked->id,
            $visit->fresh()->clinicPatient->patient_id,
            'Rejected outright — nothing about the visit changes.'
        );
    }

    // -------------------------------------------------------- eligibility

    /**
     * A representative blocked status (`in_progress`, deliberately not
     * merely a terminal one), a representative allowed status (`deferred`),
     * and the session-closed case — the full status matrix already lives in
     * VisitIdentityCorrectionTest against the token-authenticated route;
     * this proves the web re-mount enforces the identical rule.
     */
    public function test_an_in_progress_visit_cannot_be_corrected_through_the_web_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $response = $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_CORRECTION_NOT_ALLOWED')
            ->assertJsonPath('errors.details.status', 'in_progress');

        $this->assertSame($visit->clinic_patient_id, $visit->fresh()->clinic_patient_id);
    }

    public function test_a_deferred_visit_can_still_be_corrected_through_the_web_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $visit = Visit::factory()->forSession($session)->deferred()->create();

        $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertOk();
    }

    public function test_correction_is_blocked_through_the_web_mount_once_the_session_has_completed(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $session->update(['status' => 'completed']);
        $visit = Visit::factory()->forSession($session)->create(['status' => 'booked']);

        $response = $this->actingAs($staff, 'staff_web')
            ->postJson($this->url($visit), ['phone' => '0922222222'])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'IDENTITY_CORRECTION_NOT_ALLOWED')
            ->assertJsonPath('errors.details.session_status', 'completed');
    }
}

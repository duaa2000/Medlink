<?php

namespace Tests\Feature\Web;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Booking creation through patient/api/visits (routes/web/patient-api.php),
 * the session-authenticated mount of the same VisitController @store the
 * Sanctum API uses. Mirrors the key cases in
 * tests/Feature/Booking/PatientBookingTest.php to confirm the reused
 * controller behaves identically under the patient_web guard — capacity
 * refusal, the Daily-window gate, and idempotent replay all being the ones
 * with the sharpest domain consequences if this route group were ever wired
 * incorrectly.
 */
class PatientBookingFlowTest extends TestCase
{
    use RefreshDatabase;

    private function clinic(array $overrides = []): Clinic
    {
        return Clinic::factory()->create(array_merge([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
        ], $overrides));
    }

    private function openSession(Clinic $clinic, string $date, array $overrides = []): SessionVisit
    {
        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $clinic->id,
            'session_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 3,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    private function tomorrow(Clinic $clinic): string
    {
        return Carbon::today($clinic->timezone ?: config('app.timezone'))->addDay()->toDateString();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_verified_patient_can_book_through_the_web_session_route(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $response = $this->actingAs($patient, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k1')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertCreated();

        $response->assertJsonPath('data.booking_channel', 'advance');

        $visit = Visit::query()->firstOrFail();
        $this->assertNotNull($visit->queue_number, 'Spec §5: numbered at creation.');
    }

    public function test_a_web_booking_over_capacity_creates_nothing(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic), [
            'max_patients' => 1,
            'advance_booking_quota' => 1,
        ]);

        $first = Patient::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($first, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k1')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertCreated();

        $second = Patient::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($second, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k2')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count(), 'A refused booking must leave no trace.');
    }

    public function test_a_web_booking_cannot_reach_daily_capacity_before_the_window_opens(): void
    {
        $clinic = $this->clinic();
        $timezone = $clinic->timezone ?: config('app.timezone');
        $today = Carbon::today($timezone)->toDateString();
        $session = $this->openSession($clinic, $today, ['max_patients' => 8, 'advance_booking_quota' => 1]);

        Carbon::setTestNow(Carbon::parse($today.' 06:00:00', $timezone));

        $patient = Patient::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($patient, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k1')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');

        $second = Patient::factory()->create(['phone_verified_at' => now()]);
        $this->actingAs($second, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k2')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertStatus(422);

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_replaying_the_idempotency_key_returns_the_original_web_booking(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $payload = ['session_visit_id' => $session->id];

        $first = $this->actingAs($patient, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-retry')
            ->postJson('/patient/api/visits', $payload)->assertCreated();

        $second = $this->actingAs($patient, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-retry')
            ->postJson('/patient/api/visits', $payload)->assertCreated();

        $this->assertEquals($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Visit::query()->count());
    }

    public function test_an_unverified_patient_is_rejected(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $patient = Patient::factory()->create(['phone_verified_at' => null]);

        $this->actingAs($patient, 'patient_web')
            ->withHeader('Idempotency-Key', 'web-k1')
            ->postJson('/patient/api/visits', ['session_visit_id' => $session->id])
            ->assertForbidden();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_a_patient_can_cancel_their_own_booking_through_the_web_route(): void
    {
        $patient = Patient::factory()->create(['phone_verified_at' => now()]);
        $visit = Visit::factory()->forPatient($patient)->create();

        $this->actingAs($patient, 'patient_web')
            ->postJson('/patient/api/visits/'.$visit->id.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }
}

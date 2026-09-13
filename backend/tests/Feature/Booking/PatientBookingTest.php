<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §4, §7.7, §18.4 — patient booking creation.
 */
class PatientBookingTest extends TestCase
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

    private function actingAsPatient(): Patient
    {
        Auth::forgetGuards();

        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'booking-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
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

    public function test_a_future_booking_is_advance_and_numbered_immediately(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $this->actingAsPatient();

        $response = $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertCreated();

        $response->assertJsonPath('data.booking_channel', 'advance');

        $visit = Visit::query()->firstOrFail();
        $this->assertNotNull($visit->queue_number, 'Spec §5: numbered at creation, not later.');

        // This session is C=8, Q=3 — `distribute(3, 5)`, which is the
        // specification's own certified reference vector in §6.3.1, labelling
        // positions {3, 6, 8} Advance. So the first Advance booking takes
        // position 3, not position 1: §8.4 route (c) claims the first free
        // position *carrying a label its channel may take*, and positions 1
        // and 2 are Daily.
        //
        // This previously asserted 1/1000, which recorded the behaviour before
        // the placement map's labels were consulted at all — Advance clustered
        // at the front of the session, exactly what §6.3.2 and invariant 11
        // exist to prevent.
        $this->assertSame(3, $visit->queue_number, 'Spec §6.3.1: first Advance-labelled position.');
        $this->assertSame(3000, $visit->sort_key, 'Spec §8.2: position 3 takes key 3000.');
        $this->assertFalse($visit->is_over_capacity);
        $this->assertNotNull($visit->attendee_name_normalized);
    }

    /**
     * §18.4 — refused outright. Patients have no override, and nothing may be
     * left behind: no row, no claimed position, no number.
     */
    public function test_a_patient_booking_over_capacity_creates_nothing(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic), ['max_patients' => 1, 'advance_booking_quota' => 1]);
        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertCreated();

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count(), 'A refused booking must leave no trace.');
    }

    /**
     * Invariant 16, the sharpest rule in §7.7: today, before the window opens,
     * a patient may not have Daily capacity even though positions sit free.
     * Advance stays open to them until its quota runs out.
     */
    public function test_a_patient_cannot_reach_daily_capacity_before_the_window_opens(): void
    {
        $clinic = $this->clinic();
        $today = Carbon::today($clinic->timezone ?: config('app.timezone'))->toDateString();
        $session = $this->openSession($clinic, $today, ['max_patients' => 8, 'advance_booking_quota' => 1]);

        // 08:00 local, with the window opening two hours before a 09:00 start.
        Carbon::setTestNow(Carbon::parse($today.' 06:00:00', $clinic->timezone ?: config('app.timezone')));

        $this->actingAsPatient();
        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');

        // The Advance quota is now spent. Daily capacity remains, and must stay
        // out of reach until the window opens.
        $this->actingAsPatient();
        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(422);

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_a_patient_booking_today_after_the_window_opens_is_daily(): void
    {
        $clinic = $this->clinic();
        $timezone = $clinic->timezone ?: config('app.timezone');
        $today = Carbon::today($timezone)->toDateString();
        $session = $this->openSession($clinic, $today);

        // 08:00 local: after a 07:00 opening, before the 11:00 midpoint.
        Carbon::setTestNow(Carbon::parse($today.' 08:00:00', $timezone));

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'daily');
    }

    /** §7.2 — the window closes at the planned midpoint, 11:00 for a 09:00-13:00 session. */
    public function test_a_patient_has_no_route_once_the_window_closes(): void
    {
        $clinic = $this->clinic();
        $timezone = $clinic->timezone ?: config('app.timezone');
        $today = Carbon::today($timezone)->toDateString();
        $session = $this->openSession($clinic, $today, ['advance_booking_quota' => 0]);

        Carbon::setTestNow(Carbon::parse($today.' 12:00:00', $timezone));

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(422);
    }

    /** §4.1 — same account, same session, different attendees is legitimate. */
    public function test_one_account_may_book_two_different_attendees(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', [
                'session_visit_id' => $session->id,
                'attendee_name' => 'أحمد علي',
            ])->assertCreated();

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/patient/visits', [
                'session_visit_id' => $session->id,
                'attendee_name' => 'سارة علي',
            ])->assertCreated();

        $this->assertSame(2, Visit::query()->count());
    }

    public function test_booking_the_same_attendee_twice_is_refused(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $this->actingAsPatient();

        $payload = ['session_visit_id' => $session->id, 'attendee_name' => 'أحمد علي'];

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', $payload)->assertCreated();

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/patient/visits', $payload)
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count());
    }

    /** §17 — a retry after a timeout returns the original, never a second booking. */
    public function test_replaying_the_key_returns_the_original_booking(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $this->actingAsPatient();

        $payload = ['session_visit_id' => $session->id];

        $first = $this->withHeader('Idempotency-Key', 'retry-me')
            ->postJson('/api/v1/patient/visits', $payload)->assertCreated();

        $second = $this->withHeader('Idempotency-Key', 'retry-me')
            ->postJson('/api/v1/patient/visits', $payload)->assertCreated();

        $this->assertEquals($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Visit::query()->count());
    }

    /**
     * §18.4 and §8.3: both are staff-only. Accepting either from a patient
     * would invite a client to try its luck, so they are rejected outright
     * rather than quietly ignored.
     */
    public function test_a_patient_cannot_send_staff_only_fields(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));
        $this->actingAsPatient();

        foreach (['confirm_over_capacity' => true, 'requested_time' => '10:00', 'queue_number' => 1] as $field => $value) {
            $this->withHeader('Idempotency-Key', "k-{$field}")
                ->postJson('/api/v1/patient/visits', [
                    'session_visit_id' => $session->id,
                    $field => $value,
                ])->assertStatus(422);
        }

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_a_past_session_cannot_be_booked(): void
    {
        $clinic = $this->clinic();
        $timezone = $clinic->timezone ?: config('app.timezone');
        $session = $this->openSession($clinic, Carbon::today($timezone)->subDay()->toDateString());
        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(422);

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_booking_requires_authentication(): void
    {
        $clinic = $this->clinic();
        $session = $this->openSession($clinic, $this->tomorrow($clinic));

        Auth::forgetGuards();

        $this->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertUnauthorized();
    }
}

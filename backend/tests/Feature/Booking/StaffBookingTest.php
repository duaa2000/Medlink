<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §9, §18.4, Booking Policy §24 — staff booking.
 *
 * Implements user stories US-S14 to US-S16.
 */
class StaffBookingTest extends TestCase
{
    use RefreshDatabase;

    private ClinicStaff $staff;

    private function staffAt(array $clinicOverrides = []): ClinicStaff
    {
        $clinic = Clinic::factory()->create(array_merge([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
        ], $clinicOverrides));

        $this->staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        return $this->staff;
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'staff-booking-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function openSession(ClinicStaff $staff, array $overrides = []): SessionVisit
    {
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 8,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    private function url(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/visits";
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------- identity (Booking Policy §24)

    public function test_an_unknown_phone_creates_an_unverified_patient(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد علي',
            ])->assertCreated();

        $patient = Patient::query()->where('phone', '0912345678')->firstOrFail();

        $this->assertNull(
            $patient->phone_verified_at,
            'Nobody has proved they hold the number; only the OTP flow can establish that.'
        );
    }

    /**
     * The rule the requirement contradicted itself on: an existing phone reuses
     * the patient. A second live record for one phone is impossible anyway —
     * `patients` is unique on `(phone, is_active)`.
     */
    public function test_a_known_phone_reuses_the_existing_patient(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $existing = Patient::factory()->create([
            'phone' => '0912345678',
            'full_name' => 'أحمد علي',
            'phone_verified_at' => now(),
        ]);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد ع.',
            ])->assertCreated();

        $this->assertSame(1, Patient::query()->where('phone', '0912345678')->count());
        $this->assertSame($existing->id, Visit::query()->firstOrFail()->clinicPatient->patient_id);
    }

    /**
     * §24: the entered name belongs to the booking, never to the account. A
     * clinic must not be able to rename someone by booking for them.
     */
    public function test_the_entered_name_never_overwrites_the_patients_own_name(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $existing = Patient::factory()->create([
            'phone' => '0912345678',
            'full_name' => 'أحمد علي',
            'phone_verified_at' => now(),
        ]);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'اسم مختلف تماما',
            ])->assertCreated();

        $this->assertSame('أحمد علي', $existing->fresh()->full_name);
        $this->assertSame('اسم مختلف تماما', Visit::query()->firstOrFail()->attendee_name);
    }

    // ------------------------------------------------------ channel (§7.7, §3)

    /**
     * Invariant 3, and the mistake this whole area exists to prevent: a walk-in
     * entered before the Daily window opens is an **Advance** booking.
     */
    public function test_a_staff_booking_is_not_automatically_daily(): void
    {
        $staff = $this->staffAt();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $today = Carbon::today($timezone)->toDateString();
        $session = $this->openSession($staff, ['session_date' => $today]);

        // 06:00 local — before the window opens at 07:00 for a 09:00 start.
        Carbon::setTestNow(Carbon::parse($today.' 06:00:00', $timezone));
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد علي',
            ])->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');
    }

    /** §7.4, §9 — staff are not subject to the patient's window gate. */
    public function test_staff_may_add_after_the_window_has_closed(): void
    {
        $staff = $this->staffAt();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $today = Carbon::today($timezone)->toDateString();
        $session = $this->openSession($staff, ['session_date' => $today]);

        // 12:00 local, past the 11:00 midpoint that closes the window.
        Carbon::setTestNow(Carbon::parse($today.' 12:00:00', $timezone));
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد علي',
            ])->assertCreated();
    }

    // -------------------------------------------------------- capacity (§18.4)

    /**
     * §18.4: never silently rejected, and never silently accepted either. The
     * first request warns with both figures so the interface can show Booking
     * Policy §16's mandated warning without doing arithmetic of its own.
     */
    public function test_exceeding_capacity_warns_before_it_creates(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff, ['max_patients' => 1, 'advance_booking_quota' => 1]);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), ['phone' => '0911111111', 'attendee_name' => 'أول'])
            ->assertCreated();

        $response = $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), ['phone' => '0922222222', 'attendee_name' => 'ثاني'])
            ->assertStatus(409);

        $response->assertJsonPath('errors.code', 'OVER_CAPACITY_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.capacity.max_patients', 1)
            ->assertJsonPath('errors.details.capacity.current.active_booked_visits', 1)
            ->assertJsonPath('errors.details.capacity.current.over_capacity_count', 0)
            ->assertJsonPath('errors.details.capacity.resulting.active_booked_visits', 2)
            ->assertJsonPath('errors.details.capacity.resulting.over_capacity_count', 1);

        $this->assertSame(1, Visit::query()->count(), 'The warning must create nothing.');
    }

    public function test_confirming_creates_the_booking_and_stamps_the_snapshot(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff, ['max_patients' => 1, 'advance_booking_quota' => 1]);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), ['phone' => '0911111111', 'attendee_name' => 'أول'])
            ->assertCreated();

        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222',
                'attendee_name' => 'ثاني',
                'confirm_over_capacity' => true,
                // capacity and the Advance quota are both 1, so the second
                // booking is past the quota too (Spec §7.7, D6).
                'confirm_advance_quota' => true,
            ])->assertCreated();

        $second = Visit::query()->orderByDesc('id')->firstOrFail();
        $this->assertTrue($second->is_over_capacity, 'Spec §18.3: the booking that exceeds is flagged.');

        $first = Visit::query()->orderBy('id')->firstOrFail();
        $this->assertFalse(
            $first->is_over_capacity,
            'An immutable snapshot: the earlier booking was within capacity and stays so.'
        );
    }

    // ------------------------------------------------------- placement (§8.3)

    /** Route (b): a requested time landing on a free position claims it. */
    public function test_a_requested_time_claims_the_matching_position(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Position 4 sits at 09:45 for a 09:00 start with 15-minute slots.
        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد',
                'requested_time' => '09:45',
            ])->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $this->assertSame(4000, $visit->sort_key);
        $this->assertSame(4, $visit->queue_number);
    }

    /**
     * Route (a): squeezed between two claimed appointments. §8.5 step 5 — the
     * insertion has no number of its own to take and gets one when called.
     */
    public function test_an_insertion_between_claimed_positions_has_no_queue_number(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($session), [
                'phone' => '0911111111', 'attendee_name' => 'أول', 'requested_time' => '09:30',
            ])->assertCreated();

        // The neighbour behind, so no position is free between the two.
        $this->withHeader('Idempotency-Key', 'k0')
            ->postJson($this->url($session), [
                'phone' => '0900000000', 'attendee_name' => 'تالٍ', 'requested_time' => '09:45',
            ])->assertCreated();

        // 09:30 falls inside the first appointment: the booking goes after it,
        // published later than typed, so the employee confirms.
        $this->withHeader('Idempotency-Key', 'k2')
            ->postJson($this->url($session), [
                'phone' => '0922222222', 'attendee_name' => 'ثاني', 'requested_time' => '09:30',
                'confirm_schedule_drift' => true,
            ])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(3500, $inserted->sort_key);
        $this->assertNull($inserted->queue_number);

        $this->assertSame(
            3,
            Visit::query()->orderBy('id')->firstOrFail()->queue_number,
            'The neighbour keeps its number: nobody is renumbered.'
        );
    }

    /** §8.5 — three insertions fit one gap; a fourth fails outright. */
    public function test_a_fourth_insertion_into_one_gap_is_refused(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        // Claims position 4 (09:45) and position 3 (09:30), then fills the gap
        // between them three times. An insertion typed inside an appointment is
        // placed after it, which needs the employee's confirmation; that is not
        // what is under test here.
        $this->withHeader('Idempotency-Key', 'k0')
            ->postJson($this->url($session), [
                'phone' => '0900000000', 'attendee_name' => 'تالٍ', 'requested_time' => '09:45',
            ])->assertCreated();

        foreach (range(1, 4) as $i) {
            $this->withHeader('Idempotency-Key', "k{$i}")
                ->postJson($this->url($session), [
                    'phone' => "091000000{$i}",
                    'attendee_name' => "مريض {$i}",
                    'requested_time' => '09:30',
                    'confirm_schedule_drift' => true,
                ])->assertCreated();
        }

        $this->withHeader('Idempotency-Key', 'k5')
            ->postJson($this->url($session), [
                'phone' => '0910000005',
                'attendee_name' => 'مريض 5',
                'requested_time' => '09:30',
            ])->assertStatus(422);

        $this->assertSame(5, Visit::query()->count(), 'Both positions plus three insertions, and no more.');
    }

    // ---------------------------------------------------------- authorization

    public function test_another_clinics_session_cannot_be_booked_into(): void
    {
        $staff = $this->staffAt();
        $this->authenticate($staff);

        $otherClinicStaff = $this->staffAt();
        $otherSession = $this->openSession($otherClinicStaff);

        // Re-authenticate as the first clinic's employee.
        $this->authenticate($staff);

        $this->withHeader('Idempotency-Key', 'k1')
            ->postJson($this->url($otherSession), [
                'phone' => '0912345678',
                'attendee_name' => 'أحمد',
            ])->assertForbidden();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_both_roles_may_add_a_patient(): void
    {
        foreach (['doctor', 'secretary'] as $role) {
            $clinic = Clinic::factory()->create([
                'status' => 'active',
                'daily_booking_enabled' => true,
                'daily_booking_opens_minutes_before' => 120,
                'standard_appointment_duration_minutes' => 15,
            ]);

            $staff = ClinicStaff::factory()->create([
                'clinic_id' => $clinic->id, 'role' => $role, 'status' => 'active',
            ]);
            $this->staff = $staff;

            $session = $this->openSession($staff);
            $this->authenticate($staff);

            $this->withHeader('Idempotency-Key', "k-{$role}")
                ->postJson($this->url($session), [
                    'phone' => '091000000'.($role === 'doctor' ? '1' : '2'),
                    'attendee_name' => 'مريض',
                ])->assertCreated();
        }
    }

    /** The session comes from the route, so a body copy would be ambiguous. */
    public function test_server_controlled_fields_are_rejected(): void
    {
        $staff = $this->staffAt();
        $session = $this->openSession($staff);
        $this->authenticate($staff);

        foreach (['session_visit_id' => 1, 'queue_number' => 5, 'is_over_capacity' => true] as $field => $value) {
            $this->withHeader('Idempotency-Key', "k-{$field}")
                ->postJson($this->url($session), [
                    'phone' => '0912345678',
                    'attendee_name' => 'أحمد',
                    $field => $value,
                ])->assertStatus(422);
        }

        $this->assertSame(0, Visit::query()->count());
    }
}

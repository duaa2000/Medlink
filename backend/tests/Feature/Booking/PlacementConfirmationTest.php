<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §7.7, §8.4–§8.5, §12.2b — a staff-typed time is honoured
 * exactly, mapped onto the delay-adjusted timeline, and nothing that differs
 * from what was typed is ever applied without the employee's confirmation.
 *
 * Also covers the start anchor (an unstarted duty starts at its planned
 * start, a started one strictly after `actual_started_at`), the Advance
 * window, the staff Advance-quota confirmation, and that the 3-per-gap cap
 * keeps counting vacated appointments.
 *
 * Every test that depends on the clock sets it **before** authenticating, so
 * the API token is issued at the simulated moment.
 */
class PlacementConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'Asia/Damascus';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staffAt(): ClinicStaff
    {
        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => self::TIMEZONE,
        ]);

        return ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);
    }

    private function authenticate(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'placement-confirmation-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function at(string $time, int $daysAhead = 0): Carbon
    {
        return Carbon::parse(Carbon::today(self::TIMEZONE)->addDays($daysAhead)->toDateString().' '.$time.':00', self::TIMEZONE);
    }

    private function dutySession(ClinicStaff $staff, int $daysAhead, array $overrides = []): SessionVisit
    {
        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today(self::TIMEZONE)->addDays($daysAhead)->toDateString(),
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

    private function add(SessionVisit $session, string $key, int $n, array $extra = [])
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson($this->url($session), array_merge([
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ], $extra));
    }

    private function clinicTime(Carbon|CarbonImmutable $time): string
    {
        return $time->clone()->setTimezone(self::TIMEZONE)->format('H:i');
    }

    private function freshResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));
    }

    // ------------------------------------------- exact time, delay-adjusted

    /** D1/D2: no snapping to a slot start. */
    public function test_a_requested_time_is_kept_exactly_not_rounded_to_a_slot(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        // Position 4 spans 09:45-10:00; 09:50 lies inside it.
        $this->add($session, 'k1', 1, ['requested_time' => '09:50'])->assertCreated();

        $visit = Visit::query()->firstOrFail();

        $this->assertSame(4000, $visit->sort_key);
        $this->assertSame(4, $visit->queue_number);
        $this->assertSame('09:50', $this->clinicTime($visit->requested_slot_time));
        $this->assertSame('09:50', $this->clinicTime($this->freshResolver()->forVisit($visit->fresh())));
    }

    /**
     * D1: in a duty running late, the typed time lands on the position whose
     * *published* time contains it, and its Expected Time is that time — the
     * delay that already existed does not push it later.
     */
    public function test_a_typed_time_in_a_delayed_duty_uses_the_delay_adjusted_timeline(): void
    {
        $staff = $this->staffAt();
        Carbon::setTestNow($this->at('10:07'));
        $session = $this->dutySession($staff, 0, ['max_patients' => 20, 'advance_booking_quota' => 20, 'end_time' => '19:00:00']);
        $this->authenticate($staff);

        // 09:00 planned, 10:07 now, not started: delay floor(67/5)*5 = 65 min,
        // so the delay-adjusted timeline starts at 10:05. 10:35 is 30 minutes
        // in: position 3. (On the planned grid it would have been position 7.)
        $this->add($session, 'k1', 1, ['requested_time' => '10:35'])->assertCreated();

        $visit = Visit::query()->firstOrFail();

        $this->assertSame(3000, $visit->sort_key);
        $this->assertSame(3, $visit->queue_number);
        $this->assertSame('10:35', $this->clinicTime($visit->requested_slot_time));
        $this->assertSame('10:35', $this->clinicTime($this->freshResolver()->forVisit($visit->fresh())));
    }

    public function test_a_requested_time_that_has_already_passed_is_refused(): void
    {
        $staff = $this->staffAt();
        Carbon::setTestNow($this->at('10:07'));
        $session = $this->dutySession($staff, 0, ['max_patients' => 20, 'advance_booking_quota' => 20]);
        $this->authenticate($staff);

        $response = $this->add($session, 'k1', 1, ['requested_time' => '09:30']);

        $response->assertStatus(422);
        $this->assertSame('REQUESTED_TIME_IN_PAST', $response->json('errors.code'));
        $this->assertSame(0, Visit::query()->count());
    }

    // ------------------------------------------------------- start anchor (D4)

    public function test_before_the_planned_start_an_unstarted_duty_refuses_the_time(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        $response = $this->add($session, 'k1', 1, ['requested_time' => '08:30']);

        $response->assertStatus(422);
        $this->assertSame('REQUESTED_TIME_BEFORE_SESSION_START', $response->json('errors.code'));
        $this->assertSame(0, Visit::query()->count());

        $this->add($session, 'k2', 1, ['requested_time' => '09:00'])->assertCreated();
    }

    public function test_a_started_duty_requires_a_time_strictly_after_the_actual_start(): void
    {
        $staff = $this->staffAt();
        Carbon::setTestNow($this->at('10:10'));
        // A start recorded in the future of "now" is contrived, but it is the
        // only way to reach the anchor without the past-time check answering
        // first: the rule is defensive, and must hold on its own.
        $session = $this->dutySession($staff, 0, [
            'max_patients' => 20,
            'advance_booking_quota' => 20,
            'actual_started_at' => $this->at('10:20'),
        ]);
        $this->authenticate($staff);

        $before = $this->add($session, 'k1', 1, ['requested_time' => '10:15']);
        $before->assertStatus(422);
        $this->assertSame('REQUESTED_TIME_BEFORE_SESSION_START', $before->json('errors.code'));

        $exactly = $this->add($session, 'k2', 2, ['requested_time' => '10:20']);
        $exactly->assertStatus(422);
        $this->assertSame('REQUESTED_TIME_BEFORE_SESSION_START', $exactly->json('errors.code'), 'Strictly after, not at.');

        $this->assertSame(0, Visit::query()->count());
    }

    // --------------------------------------------- confirmations (Inv. 1)

    public function test_a_time_beyond_the_duty_needs_confirmation_and_names_the_slot_it_would_take(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        $first = $this->add($session, 'k1', 1, ['requested_time' => '14:00']);

        $first->assertStatus(409);
        $this->assertSame('SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', $first->json('errors.code'));
        $this->assertSame(['moved_to_next_available'], $first->json('errors.details.adjustments'));
        $this->assertStringContainsString('09:00', $first->json('message'));
        $this->assertSame(0, Visit::query()->count(), 'Nothing is created, numbered or keyed before the confirmation.');

        $this->add($session, 'k2', 1, [
            'requested_time' => '14:00',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $first->json('errors.details.placement_time'),
        ])->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $this->assertSame(1000, $visit->sort_key, 'The first available position, exactly as the confirmation said.');
        $this->assertNull($visit->requested_slot_time, 'The typed time was not what was placed, so none is stored.');
    }

    public function test_an_extra_appointment_on_the_duty_is_confirmed_in_clinic_wording(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1, ['max_patients' => 1, 'advance_booking_quota' => 1]);
        $this->authenticate($staff);
        $this->add($session, 'k1', 1)->assertCreated();

        // Past capacity and past the quota, both confirmed first; then the
        // placement itself is what is under test.
        $extra = ['requested_time' => '14:00', 'confirm_over_capacity' => true, 'confirm_advance_quota' => true];

        $warned = $this->add($session, 'k2', 2, $extra);
        $warned->assertStatus(409);
        $this->assertSame(['extra_appointment_on_duty'], $warned->json('errors.details.adjustments'));
        $this->assertStringContainsString('موعد إضافي على الدوام', $warned->json('message'));
        $this->assertSame(1, Visit::query()->count());

        $this->add($session, 'k3', 2, $extra + [
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $warned->json('errors.details.placement_time'),
        ])->assertCreated();

        $this->assertSame(2000, Visit::query()->orderByDesc('id')->firstOrFail()->sort_key);
    }

    public function test_a_stale_confirmation_is_asked_again_not_accepted(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        $stale = $this->add($session, 'k1', 1, [
            'requested_time' => '14:00',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => '2000-01-01T00:00:00+00:00',
        ]);

        $stale->assertStatus(409);
        $this->assertSame('SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', $stale->json('errors.code'));
        $this->assertSame(0, Visit::query()->count());
    }

    /**
     * Spec §8.3 (v10): a time typed inside an appointment goes right after it,
     * published later than typed — so it is confirmed first, with the exact
     * time, and nothing is created until then.
     */
    public function test_a_time_inside_an_appointment_is_placed_after_it_and_confirmed_first(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        $this->add($session, 'k1', 1, ['requested_time' => '09:30'])->assertCreated();
        $this->add($session, 'k2', 2, ['requested_time' => '09:45'])->assertCreated();

        $first = $this->add($session, 'k3', 3, ['requested_time' => '09:33']);

        $first->assertStatus(409);
        $this->assertSame(['placed_after_overlap'], $first->json('errors.details.adjustments'));
        $this->assertStringContainsString('09:45', $first->json('message'), 'Shown in the clinic timezone, not UTC.');
        $this->assertSame(2, Visit::query()->count());

        $this->add($session, 'k3b', 3, [
            'requested_time' => '09:33',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $first->json('errors.details.placement_time'),
        ])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(3500, $inserted->sort_key, 'Between the two appointments, after the one that held the time.');
        $this->assertSame('09:33', $this->clinicTime($inserted->requested_slot_time), 'The time typed is what is stored.');

        // A second walk-in for the same time goes behind the first, not ahead of it.
        $second = $this->add($session, 'k4', 4, ['requested_time' => '09:33']);
        $second->assertStatus(409);
        $this->assertStringContainsString('10:00', $second->json('message'));
    }

    /**
     * D7/D8: a same-day postponement goes through the same placement and the
     * same confirmation. The shown outcome is rolled back, so nothing changes
     * until the employee confirms it.
     */
    public function test_a_postponement_to_a_time_beyond_the_duty_asks_before_moving_anyone(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        $this->add($session, 'k1', 1, ['requested_time' => '09:15'])->assertCreated();
        $original = Visit::query()->firstOrFail();

        Carbon::setTestNow($this->at('09:05'));

        $response = $this->withHeader('Idempotency-Key', 'p1')
            ->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
                'mode' => 'single',
                'visit_id' => $original->id,
                'target_time' => '14:00',
                'confirm' => true,
            ]);

        $response->assertStatus(409);
        $this->assertSame('POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', $response->json('errors.code'));
        $this->assertSame(['moved_to_next_available'], $response->json('errors.details.adjustments'));
        $this->assertSame($original->id, $response->json('errors.details.visit_id'));

        $this->assertSame(1, Visit::query()->count(), 'Nothing moved: the attempt is rolled back.');
        $this->assertSame('booked', $original->fresh()->status);
    }

    // ----------------------------------------------- Advance window (Inv. 5)

    public function test_staff_advance_booking_after_the_planned_end_needs_confirmation(): void
    {
        $staff = $this->staffAt();
        // Before the Daily window opens (07:00), so the booking is Advance.
        Carbon::setTestNow($this->at('06:00'));
        $session = $this->dutySession($staff, 0, ['end_time' => '10:00:00', 'max_patients' => 12, 'advance_booking_quota' => 12]);
        $this->authenticate($staff);

        $inside = $this->add($session, 'k1', 1, ['requested_time' => '09:30']);
        $inside->assertCreated();
        $this->assertSame('advance', $inside->json('data.booking_channel'));

        $outside = $this->add($session, 'k2', 2, ['requested_time' => '10:30']);
        $outside->assertStatus(409);
        $this->assertSame(['outside_advance_window'], $outside->json('errors.details.adjustments'));
        $this->assertSame(1, Visit::query()->count());

        $this->add($session, 'k3', 2, [
            'requested_time' => '10:30',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $outside->json('errors.details.placement_time'),
        ])->assertCreated()->assertJsonPath('data.booking_channel', 'advance');
    }

    public function test_staff_daily_booking_after_the_planned_end_needs_no_window_confirmation(): void
    {
        $staff = $this->staffAt();
        // The Daily window is open (07:00-11:00 for a 09:00-13:00 duty at 08:00).
        Carbon::setTestNow($this->at('08:00'));
        $session = $this->dutySession($staff, 0, ['end_time' => '10:00:00', 'max_patients' => 12, 'advance_booking_quota' => 12]);
        $this->authenticate($staff);

        $this->add($session, 'k1', 1, ['requested_time' => '10:30'])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'daily');
    }

    public function test_an_advance_appointment_may_start_before_the_planned_end_and_run_past_it(): void
    {
        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => self::TIMEZONE,
        ]);
        $date = Carbon::today(self::TIMEZONE)->addDay()->toDateString();
        // C=8, Q=3: Advance labels sit at positions 3, 6 and 8 (Spec §6.3.1).
        // Position 3 starts at 09:30; the duty ends at 09:35, mid-appointment.
        $session = SessionVisit::factory()->create([
            'clinic_id' => $clinic->id, 'session_date' => $date, 'start_time' => '09:00:00',
            'end_time' => '09:35:00', 'status' => 'open', 'max_patients' => 8,
            'advance_booking_quota' => 3, 'consultation_duration_minutes' => 15,
        ]);

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'p1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertCreated();

        $this->assertSame(3, Visit::query()->firstOrFail()->queue_number);
    }

    public function test_a_patient_advance_booking_cannot_start_after_the_planned_end(): void
    {
        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => self::TIMEZONE,
        ]);
        $date = Carbon::today(self::TIMEZONE)->addDay()->toDateString();
        // Every Advance-labelled position (3, 6, 8) starts at or after 09:30.
        $session = SessionVisit::factory()->create([
            'clinic_id' => $clinic->id, 'session_date' => $date, 'start_time' => '09:00:00',
            'end_time' => '09:30:00', 'status' => 'open', 'max_patients' => 8,
            'advance_booking_quota' => 3, 'consultation_duration_minutes' => 15,
        ]);

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'p1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(409);

        $this->assertSame(0, Visit::query()->count(), 'Refused: no Visit, key or number is created.');
    }

    private function actingAsPatient(): Patient
    {
        Auth::forgetGuards();

        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'placement-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
    }

    // ------------------------------------------------ Advance quota (Inv. 6)

    public function test_staff_over_the_advance_quota_confirms_and_the_booking_stays_advance(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1, ['max_patients' => 8, 'advance_booking_quota' => 2]);
        $this->authenticate($staff);

        $this->add($session, 'k1', 1)->assertCreated();
        $this->add($session, 'k2', 2)->assertCreated();

        $warned = $this->add($session, 'k3', 3);

        $warned->assertStatus(409);
        $this->assertSame('ADVANCE_QUOTA_CONFIRMATION_REQUIRED', $warned->json('errors.code'));
        $this->assertSame(
            ['quota' => 2, 'advance_booked_now' => 2, 'advance_booked_after' => 3, 'daily_capacity_now' => 6, 'daily_capacity_after' => 5],
            $warned->json('errors.details.advance_quota'),
        );
        $this->assertSame(2, Visit::query()->count());

        $this->add($session, 'k4', 3, ['confirm_advance_quota' => true])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');

        $third = Visit::query()->orderByDesc('id')->firstOrFail();
        $this->assertNotNull($third->queue_number);
        $this->assertFalse($third->is_over_capacity, 'Over the quota is not over capacity.');
        $this->assertSame(3, Visit::query()->where('booking_channel', 'advance')->count());
    }

    public function test_a_patient_over_the_advance_quota_is_refused(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1, ['max_patients' => 8, 'advance_booking_quota' => 1]);
        $this->authenticate($staff);
        $this->add($session, 'k1', 1)->assertCreated();

        $this->actingAsPatient();

        $this->withHeader('Idempotency-Key', 'p1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $session->id])
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count());
    }

    // ----------------------------------------- 3-per-gap cap (D3: unchanged)

    public function test_a_cancelled_insertion_is_taken_again_and_the_cap_of_three_still_counts_every_key(): void
    {
        $staff = $this->staffAt();
        $session = $this->dutySession($staff, 1);
        $this->authenticate($staff);

        // Positions 3 and 4, then three insertions between them.
        $this->add($session, 'k0', 0, ['requested_time' => '09:45'])->assertCreated();

        foreach (range(1, 4) as $i) {
            $this->add($session, "k{$i}", $i, ['requested_time' => '09:30', 'confirm_schedule_drift' => true])
                ->assertCreated();
        }

        // Vacate one of the three insertions.
        Visit::query()->whereNull('queue_number')->orderBy('id')->firstOrFail()->update(['status' => 'cancelled']);
        $keysBefore = Visit::query()->distinct()->count('sort_key');

        // A time typed there takes the vacated place (§8.3) — no new key, so no cap.
        $this->add($session, 'k5', 5, ['requested_time' => '09:30', 'confirm_schedule_drift' => true])
            ->assertCreated();
        $this->assertSame($keysBefore, Visit::query()->distinct()->count('sort_key'), 'No key was issued.');

        // With all three places live again, a 4th key is refused outright.
        $this->add($session, 'k6', 6, ['requested_time' => '09:30', 'confirm_schedule_drift' => true])
            ->assertStatus(422);
    }
}

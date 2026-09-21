<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §8.4a (v7, proposed) — a staff-directed booking time that is
 * itself still in the future, but whose mapped position has fallen behind
 * `now` through schedule drift, is proposed-then-confirmed rather than
 * silently redirected (the pre-v7 defect this closes) or hard-refused (which
 * stays reserved for a literally-elapsed requested time, unaffected here).
 */
class ScheduleDriftProposalTest extends TestCase
{
    use RefreshDatabase;

    private ClinicStaff $staff;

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
        ]);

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
            ->issueFor($staff, 'schedule-drift-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function openSessionToday(ClinicStaff $staff, string $timezone): SessionVisit
    {
        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 10,
            'advance_booking_quota' => 10,
            'consultation_duration_minutes' => 15,
        ]);
    }

    private function url(SessionVisit $session): string
    {
        return "/api/v1/staff/sessions/{$session->id}/visits";
    }

    /**
     * now = 10:07. Position 5's own nominal slot (10:00) has already passed,
     * even though the literal requested clock value (10:07) has not — this is
     * schedule drift, not a genuinely elapsed request.
     */
    public function test_drift_is_proposed_not_silently_substituted_or_refused(): void
    {
        $staff = $this->staffAt();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $session = $this->openSessionToday($staff, $timezone);
        $this->authenticate($staff);

        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' 10:07:00', $timezone));

        $response = $this->withHeader('Idempotency-Key', 'drift-1')
            ->postJson($this->url($session), [
                'phone' => '0911111111',
                'attendee_name' => 'مريض',
                'requested_time' => '10:07',
            ]);

        $response->assertStatus(409);
        $this->assertSame('SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', $response->json('errors.code'));
        // Position 6 (10:15) is the nearest position not itself already
        // elapsed — positions 1-5 (09:00 through 10:00) have all passed too.
        $this->assertSame(6, $response->json('errors.details.proposed_alternative.position'));

        $this->assertSame(0, Visit::query()->count(), 'Nothing is created on the strength of the first request.');
    }

    public function test_confirming_the_proposal_creates_the_booking_at_the_alternative(): void
    {
        $staff = $this->staffAt();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $session = $this->openSessionToday($staff, $timezone);
        $this->authenticate($staff);

        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' 10:07:00', $timezone));

        $this->withHeader('Idempotency-Key', 'drift-2')
            ->postJson($this->url($session), [
                'phone' => '0911111111',
                'attendee_name' => 'مريض',
                'requested_time' => '10:07',
                'confirm_schedule_drift' => true,
            ])->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $this->assertSame(6000, $visit->sort_key);
        $this->assertSame(6, $visit->queue_number);
    }

    /**
     * Case 2, unchanged from v6.4: a literal requested time already before
     * `now` is a hard refusal, never a proposal.
     */
    public function test_a_literally_elapsed_requested_time_is_still_refused_outright(): void
    {
        $staff = $this->staffAt();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $session = $this->openSessionToday($staff, $timezone);
        $this->authenticate($staff);

        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' 10:07:00', $timezone));

        $response = $this->withHeader('Idempotency-Key', 'drift-3')
            ->postJson($this->url($session), [
                'phone' => '0911111111',
                'attendee_name' => 'مريض',
                'requested_time' => '09:30',
            ]);

        $response->assertStatus(422);
        $this->assertSame('REQUESTED_TIME_IN_PAST', $response->json('errors.code'));
    }
}

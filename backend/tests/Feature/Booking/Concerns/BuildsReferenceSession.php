<?php

namespace Tests\Feature\Booking\Concerns;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * The fixture shared by the available-slots tests (Scheduling Spec v12).
 *
 * **The reference session.** Today, 09:00–12:00, consultation duration 10
 * minutes, `max_patients` 18, Advance quota 0 (every position is Daily-labelled),
 * started on time at 09:00, no pause, clock 09:20, Daily window open. Queue:
 *
 *   p1 completed (ended 09:09) · p2 cancelled · p3 in progress (since 09:20) ·
 *   p4 booked · p5 cancelled · p6 booked · p7 never booked · p8 booked ·
 *   p9–p18 never booked.
 *
 * Published times: p3 09:20, p4 09:30, p6 09:50, p8 10:10. The place vacated by
 * p5 would publish 09:40; the first never-booked place is p7 (10:00); the end of
 * the queue is p9 (10:20). The same numbers the mobile document's golden
 * scenarios quote.
 *
 * The clock is frozen **before** the API token is issued, so the token is issued
 * at the simulated moment (a frozen later time would otherwise outlive its TTL).
 */
trait BuildsReferenceSession
{
    private const TIMEZONE = 'Asia/Damascus';

    private ClinicStaff $staff;

    private SessionVisit $session;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse(Carbon::today(self::TIMEZONE)->toDateString().' '.$time.':00', self::TIMEZONE);
    }

    /**
     * @param  array<string, mixed>  $sessionOverrides
     * @param  array<string, mixed>  $clinicOverrides
     */
    private function referenceSession(string $now = '09:20', array $sessionOverrides = [], array $clinicOverrides = [], bool $started = true): void
    {
        Carbon::setTestNow($this->at($now));

        $clinic = Clinic::factory()->create(array_merge([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 10,
            'timezone' => self::TIMEZONE,
        ], $clinicOverrides));

        $this->staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->session = SessionVisit::factory()->forClinic($clinic)->create();
        $this->session->forceFill(array_merge([
            'session_date' => Carbon::today(self::TIMEZONE)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
            'consultation_duration_minutes' => 10,
            'status' => 'open',
            'max_patients' => 18,
            'advance_booking_quota' => 0,
            // ->utc(): the datetime cast stores the digits the instance shows.
            'actual_started_at' => $started ? $this->at('09:00')->utc() : null,
            'accumulated_delay_seconds' => 0,
        ], $sessionOverrides))->save();
        $this->session = $this->session->fresh();

        $this->authenticateAs($this->staff);
    }

    private function authenticateAs(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.app(ApiTokenService::class)
            ->issueFor($staff, 'available-slots-test', '127.0.0.1', ['*'])
            ->accessToken);
    }

    private function visit(int $key, string $status = 'booked', array $attributes = []): Visit
    {
        return Visit::factory()->forSession($this->session)->create(array_merge([
            'sort_key' => $key,
            'queue_number' => intdiv($key, 1000),
            'status' => $status,
        ], $attributes));
    }

    /** The reference queue described above. */
    private function referenceQueue(): void
    {
        $this->visit(1000, 'completed', ['started_at' => $this->at('09:00')->utc(), 'ended_at' => $this->at('09:09')->utc()]);
        $this->visit(2000, 'cancelled');
        $this->visit(3000, 'in_progress', ['started_at' => $this->at('09:20')->utc()]);
        $this->visit(4000);
        $this->visit(5000, 'cancelled');
        $this->visit(6000);
        $this->visit(8000);
    }

    private function slotsUrl(?SessionVisit $session = null): string
    {
        return '/api/v1/staff/sessions/'.($session ?? $this->session)->id.'/available-slots';
    }

    private function visitsUrl(?SessionVisit $session = null): string
    {
        return '/api/v1/staff/sessions/'.($session ?? $this->session)->id.'/visits';
    }

    /** A clinic-local "H:i" for an ISO 8601 instant. */
    private function clock(string $iso): string
    {
        return Carbon::parse($iso)->setTimezone(self::TIMEZONE)->format('H:i');
    }

    /**
     * The offered list as `slot_key => "H:i"`.
     *
     * @return array<int, string>
     */
    private function offered(?SessionVisit $session = null): array
    {
        $response = $this->getJson($this->slotsUrl($session))->assertOk();

        $slots = [];

        foreach ($response->json('data.slots') as $slot) {
            $slots[$slot['slot_key']] = $this->clock($slot['time']);
        }

        return $slots;
    }

    /**
     * A staff booking, by key, by typed time or by neither.
     *
     * @param  array<string, mixed>  $extra
     */
    private function book(string $idempotencyKey, int $n, array $extra = [], ?SessionVisit $session = null)
    {
        return $this->withHeader('Idempotency-Key', $idempotencyKey)
            ->postJson($this->visitsUrl($session), array_merge([
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ], $extra));
    }

    /** Expected Time of a visit as "H:i" in the clinic's timezone, or null. */
    private function expected(Visit $visit): ?string
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))
            ?->timezone(self::TIMEZONE)
            ->format('H:i');
    }
}

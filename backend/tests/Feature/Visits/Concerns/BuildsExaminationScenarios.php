<?php

namespace Tests\Feature\Visits\Concerns;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * A running session, planned 09:00 with 15-minute consultations, a frozen clock
 * and an authenticated staff member — the situation every "Examine now" test
 * starts from.
 *
 * The clock is frozen **before** the API token is issued, so the token is
 * created at the simulated moment and never looks expired to the guard.
 */
trait BuildsExaminationScenarios
{
    private const TIMEZONE = 'Asia/Damascus';

    private Clinic $clinic;

    private ClinicStaff $staff;

    private SessionVisit $session;

    /**
     * @param  array<string, mixed>  $session  Overrides for the session row.
     */
    protected function prepareScenario(string $now = '09:20', array $session = []): void
    {
        Carbon::setTestNow($this->at($now));

        $this->clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => self::TIMEZONE,
        ]);

        $this->staff = ClinicStaff::factory()->create([
            'clinic_id' => $this->clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->session = SessionVisit::factory()->create(array_merge([
            'clinic_id' => $this->clinic->id,
            'session_date' => Carbon::today(self::TIMEZONE)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 20,
            'advance_booking_quota' => 6,
            'consultation_duration_minutes' => 15,
            // ->utc(): the datetime cast stores the digits the instance shows.
            'actual_started_at' => $this->at('09:00')->utc(),
        ], $session));

        $this->authenticateAs($this->staff);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function authenticateAs(ClinicStaff $staff): void
    {
        Auth::forgetGuards();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'examination-scenario', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);
    }

    protected function at(string $time): Carbon
    {
        return Carbon::parse(Carbon::today(self::TIMEZONE)->toDateString().' '.$time.':00', self::TIMEZONE);
    }

    /**
     * A visit on the place at `$position` (key `position × 1000`, number
     * `position`), the way booking creation would have left it.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function visitAt(int $position, string $status = 'booked', array $attributes = []): Visit
    {
        return Visit::factory()->forSession($this->session)->create(array_merge([
            'sort_key' => $position * 1000,
            'queue_number' => $position,
            'status' => $status,
        ], $attributes));
    }

    /**
     * The reference queue: p1 done, p2 did not attend, p3 and p4 waiting, p5 is
     * the patient the tests examine, p6 was never booked, p7 and p8 waiting.
     *
     * @return array<int, Visit> Keyed by position.
     */
    protected function seedReferenceQueue(): array
    {
        return [
            1 => $this->visitAt(1, 'completed', ['started_at' => $this->at('09:00')->utc(), 'ended_at' => $this->at('09:12')->utc()]),
            2 => $this->visitAt(2, 'no_show'),
            3 => $this->visitAt(3),
            4 => $this->visitAt(4),
            5 => $this->visitAt(5),
            7 => $this->visitAt(7),
            8 => $this->visitAt(8),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function examine(Visit $visit, array $body = [])
    {
        return $this->postJson("/api/v1/staff/visits/{$visit->id}/examine-now", $body);
    }

    /**
     * The queue payload as the staff screen receives it.
     *
     * @return array<string, mixed>
     */
    protected function queue(): array
    {
        // `ExpectedTimeResolver` is bound as `scoped` so it can memoise one
        // session's ordering for the length of one request. Within a test the
        // same application instance serves every call, so without this a second
        // read would silently return the first read's times — and every
        // "before and after" comparison would pass for the wrong reason.
        $this->app->forgetScopedInstances();

        return $this->getJson("/api/v1/staff/sessions/{$this->session->id}/visits")
            ->assertOk()
            ->json('data');
    }

    /**
     * Expected Time per visit id as "H:i" in the clinic's timezone, or null
     * when none is published.
     *
     * @return array<int, string|null>
     */
    protected function shownTimes(): array
    {
        $times = [];

        foreach ($this->queue()['items'] as $item) {
            $times[$item['id']] = $item['expected_time'] === null
                ? null
                : Carbon::parse($item['expected_time'])->timezone(self::TIMEZONE)->format('H:i');
        }

        return $times;
    }

    protected function addVisit(string $key, int $n)
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/staff/sessions/{$this->session->id}/visits", [
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ]);
    }
}

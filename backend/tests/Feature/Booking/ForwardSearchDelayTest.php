<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §8.4 step 1 (v8.1) — the forward search skips a slot only when
 * the time it would be *shown* has passed: its slot plus the session's delay.
 *
 * Planned 09:00, `D = 10`, clock 09:16, the duty not started: the live delay is
 * `floor(16 / 5) × 5 = 15` minutes, so the slots are shown at 09:15, 09:25,
 * 09:35 … The first no-time booking takes the second (09:25) — not the third
 * (09:35), which is what testing the undelayed grid (09:10 < 09:16) produced.
 */
class ForwardSearchDelayTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'Asia/Damascus';

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow($this->at('09:16'));

        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 10,
            'timezone' => self::TIMEZONE,
        ]);

        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->session = SessionVisit::factory()->create([
            'clinic_id' => $clinic->id,
            'session_date' => Carbon::today(self::TIMEZONE)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 3,
            'consultation_duration_minutes' => 10,
        ]);

        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.app(ApiTokenService::class)
            ->issueFor($staff, 'forward-search-delay-test', '127.0.0.1', ['*'])
            ->accessToken);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse(Carbon::today(self::TIMEZONE)->toDateString().' '.$time.':00', self::TIMEZONE);
    }

    private function add(string $key, int $n)
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/staff/sessions/{$this->session->id}/visits", [
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ]);
    }

    private function shownAt(Visit $visit): string
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))
            ->timezone(self::TIMEZONE)
            ->format('H:i');
    }

    public function test_the_first_no_time_booking_takes_the_first_slot_still_ahead_once_delay_is_counted(): void
    {
        $this->add('first', 1)->assertCreated();
        $this->add('second', 2)->assertCreated();

        $first = Visit::query()->orderBy('id')->firstOrFail();
        $second = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(2000, $first->sort_key, 'Slot 1 is shown at 09:15, already behind 09:16; slot 2 (09:25) is the first still ahead.');
        $this->assertSame(2, $first->queue_number);
        $this->assertSame('09:25', $this->shownAt($first));

        $this->assertSame(3000, $second->sort_key);
        $this->assertSame('09:35', $this->shownAt($second));
    }

    public function test_without_delay_the_search_is_unchanged(): void
    {
        // 08:30 is before the planned start: no delay, so slot 1 (09:00) is ahead.
        Carbon::setTestNow($this->at('08:30'));

        $this->add('first', 1)->assertCreated();

        $first = Visit::query()->firstOrFail();
        $this->assertSame(1000, $first->sort_key);
        $this->assertSame('09:00', $this->shownAt($first));
    }
}

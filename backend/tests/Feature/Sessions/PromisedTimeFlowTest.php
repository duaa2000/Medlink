<?php

namespace Tests\Feature\Sessions;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec §12.2b, §12.3a (v9) — a booking keeps the time it was
 * promised; the delay of a session whose doctor has not started holds back the
 * first appointment and moves only whoever that overlaps, instead of pushing
 * everyone by the same amount every five minutes.
 *
 * Planned 09:00, `D = 10`. The first booking is made at 09:16 (15 minutes of
 * delay), so its slot is promised at 09:25.
 */
class PromisedTimeFlowTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'Asia/Damascus';

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeAt('09:16');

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
            ->issueFor($staff, 'promised-time-test', '127.0.0.1', ['*'])
            ->accessToken);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function freezeAt(string $time): void
    {
        Carbon::setTestNow(Carbon::parse(Carbon::today(self::TIMEZONE)->toDateString().' '.$time.':00', self::TIMEZONE));
    }

    private function add(string $key, int $n)
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/staff/sessions/{$this->session->id}/visits", [
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ]);
    }

    private function shown(Visit $visit): string
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))
            ->timezone(self::TIMEZONE)
            ->format('H:i');
    }

    /** @return array{Visit, Visit} the two bookings made at 09:16 */
    private function twoBookingsWhileLate(): array
    {
        $this->add('first', 1)->assertCreated();
        $this->add('second', 2)->assertCreated();

        return [
            Visit::query()->where('sort_key', 2000)->firstOrFail(),
            Visit::query()->where('sort_key', 3000)->firstOrFail(),
        ];
    }

    public function test_a_booking_made_while_late_stores_the_time_it_was_promised(): void
    {
        [$first, $second] = $this->twoBookingsWhileLate();

        $this->assertSame('09:25', $first->requested_slot_time->clone()->setTimezone(self::TIMEZONE)->format('H:i'));
        $this->assertSame('09:35', $second->requested_slot_time->clone()->setTimezone(self::TIMEZONE)->format('H:i'));
        $this->assertSame('09:25', $this->shown($first));
        $this->assertSame('09:35', $this->shown($second));
    }

    /** The reported case: nothing moves while the first appointment's time has not come. */
    public function test_nobody_is_pushed_before_the_clock_reaches_the_first_appointments_time(): void
    {
        [$first, $second] = $this->twoBookingsWhileLate();

        // 09:26 — ten minutes of further delay accrued (25 now), yet the first
        // appointment's promised 09:25 has only just been reached.
        $this->freezeAt('09:26');

        $this->assertSame('09:25', $this->shown($first));
        $this->assertSame('09:35', $this->shown($second), 'Before, this slid to 09:45 on its own.');
    }

    public function test_once_the_clock_passes_the_first_time_it_moves_and_carries_only_who_it_overlaps(): void
    {
        [$first, $second] = $this->twoBookingsWhileLate();

        // 09:31 — 30 minutes of delay: the doctor cannot be there before 09:30.
        $this->freezeAt('09:31');

        $this->assertSame('09:30', $this->shown($first));
        $this->assertSame('09:40', $this->shown($second), 'The second one starts when the first finishes.');
    }

    public function test_an_appointment_further_out_is_not_moved_by_the_delay_at_all(): void
    {
        [$first] = $this->twoBookingsWhileLate();

        // Booked days ago, with no delay running: its time is its slot.
        $far = Visit::factory()->forSession($this->session)->create([
            'sort_key' => 8000,
            'queue_number' => 8,
            'status' => 'booked',
        ]);

        $this->freezeAt('09:46');

        $this->assertSame('10:10', $this->shown($far), 'Slot 8 is 10:10 on the grid; 45 minutes of delay do not reach it.');
        $this->assertGreaterThan('09:25', $this->shown($first));
    }

    public function test_a_booking_made_with_no_delay_running_stores_nothing(): void
    {
        $this->freezeAt('08:30');

        $this->add('early', 1)->assertCreated();

        $visit = Visit::query()->firstOrFail();
        $this->assertNull($visit->requested_slot_time, 'Its slot time stays derived, so a template change is still followed.');
        $this->assertSame('09:00', $this->shown($visit));
    }

    public function test_starting_the_session_moves_nothing_that_was_published(): void
    {
        [$first, $second] = $this->twoBookingsWhileLate();

        $far = Visit::factory()->forSession($this->session)->create([
            'sort_key' => 8000,
            'queue_number' => 8,
            'status' => 'booked',
        ]);

        $this->freezeAt('09:26');
        $before = [$this->shown($first), $this->shown($second), $this->shown($far)];

        app(SessionLifecycleService::class)->start($this->session->fresh());

        $this->assertSame(1500, (int) $this->session->fresh()->accumulated_delay_seconds, 'The delay is still frozen at Start, as the banner reads it.');
        $this->assertSame($before, [$this->shown($first), $this->shown($second), $this->shown($far)]);
    }

    /** Spec §12.6 — across every five-minute step, nobody's time ever goes down. */
    public function test_no_time_ever_moves_earlier_as_the_clock_advances(): void
    {
        [$first, $second] = $this->twoBookingsWhileLate();

        $far = Visit::factory()->forSession($this->session)->create([
            'sort_key' => 5000,
            'queue_number' => 5,
            'status' => 'booked',
        ]);

        $previous = null;

        foreach (['09:16', '09:21', '09:26', '09:31', '09:36', '09:41', '09:46', '09:51', '10:01', '10:31'] as $time) {
            $this->freezeAt($time);

            $current = [$this->shown($first), $this->shown($second), $this->shown($far)];

            if ($previous !== null) {
                foreach ($current as $i => $shown) {
                    $this->assertGreaterThanOrEqual($previous[$i], $shown, "A time moved earlier at {$time}.");
                }
            }

            $previous = $current;
        }
    }
}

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
 * Scheduling Spec §8.3 (v10) — a staff-typed time is located among the
 * appointments as they are published, so a time that looks free on the screen is
 * free in the queue too.
 *
 * Planned 09:00, `D = 10`, twelve positions; the clock is 08:00 on the day. The
 * background appointments are placed directly so the queue can be pushed off its
 * grid exactly as a running day pushes it: slot 7 holds the literal time 10:10,
 * ten minutes behind its grid time, leaving 10:00-10:10 free after slot 6.
 */
class TypedTimeRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'Asia/Damascus';

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow($this->at('08:00'));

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
            'max_patients' => 12,
            'advance_booking_quota' => 3,
            'consultation_duration_minutes' => 10,
        ]);

        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.app(ApiTokenService::class)
            ->issueFor($staff, 'typed-time-routing-test', '127.0.0.1', ['*'])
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

    /** A background appointment at a position, optionally pushed to a literal time. */
    private function background(int $position, ?string $literal = null, string $status = 'booked'): Visit
    {
        return Visit::factory()->forSession($this->session)->create([
            'sort_key' => $position * 1000,
            'queue_number' => $position,
            'status' => $status,
            'requested_slot_time' => $literal === null ? null : $this->at($literal)->utc(),
        ]);
    }

    private function add(string $key, int $n, array $extra = [])
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/staff/sessions/{$this->session->id}/visits", array_merge([
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ], $extra));
    }

    private function shown(Visit $visit): string
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))
            ->timezone(self::TIMEZONE)
            ->format('H:i');
    }

    /** Slots 6 and 7, the second pushed ten minutes behind its grid (10:00 → 10:10). */
    private function pushedQueue(): array
    {
        return [$this->background(6), $this->background(7, '10:10')];
    }

    /** The reported case: free on the screen, so free in the queue — and nobody pushed. */
    public function test_a_free_looking_time_goes_between_the_neighbours_exactly_as_typed(): void
    {
        [$six, $seven] = $this->pushedQueue();

        $this->add('typed', 1, ['requested_time' => '10:00'])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(6500, $inserted->sort_key, 'Between 6 and 7 — the grid would have put it after 7.');
        $this->assertNull($inserted->queue_number);
        $this->assertSame('10:00', $this->shown($inserted));
        $this->assertSame('10:10', $this->shown($seven), 'Nobody behind it moved.');
        $this->assertSame('09:50', $this->shown($six));
    }

    public function test_a_time_inside_an_appointment_is_confirmed_then_placed_after_it(): void
    {
        $this->pushedQueue();

        $asked = $this->add('inside', 1, ['requested_time' => '09:55']);

        $asked->assertStatus(409);
        $this->assertSame(['placed_after_overlap'], $asked->json('errors.details.adjustments'));
        $this->assertSame(
            '10:00',
            Carbon::parse($asked->json('errors.details.placement_time'))->setTimezone(self::TIMEZONE)->format('H:i'),
        );
        $this->assertSame(2, Visit::query()->count(), 'Nothing is created before the confirmation.');

        $this->add('inside-confirmed', 1, [
            'requested_time' => '09:55',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $asked->json('errors.details.placement_time'),
        ])->assertCreated();

        $inserted = Visit::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(6500, $inserted->sort_key);
        $this->assertSame('10:00', $this->shown($inserted));
    }

    public function test_an_unclaimed_position_between_the_neighbours_is_claimed_with_its_number(): void
    {
        $this->background(5);
        $this->background(8, '10:30');

        // 10:02 is inside position 7's window on the grid (10:00-10:10), and
        // positions 6 and 7 are free between slot 5 and the pushed slot 8.
        $this->add('between', 1, ['requested_time' => '10:02'])->assertCreated();

        $claimed = Visit::query()->orderByDesc('id')->firstOrFail();

        $this->assertSame(7000, $claimed->sort_key);
        $this->assertSame(7, $claimed->queue_number, 'It takes the position\'s number.');
        $this->assertSame('10:02', $this->shown($claimed), 'And keeps the time typed.');
    }

    public function test_a_time_inside_a_vacated_place_takes_it_and_its_number(): void
    {
        $this->background(6, null, 'cancelled');
        $this->background(7, '10:10');

        $this->add('vacated', 1, ['requested_time' => '09:55'])->assertCreated();

        $taken = Visit::query()->where('status', 'booked')->where('sort_key', 6000)->firstOrFail();

        $this->assertSame(6, $taken->queue_number);
        $this->assertSame('09:55', $this->shown($taken));
        $this->assertSame('10:10', $this->shown(Visit::query()->where('sort_key', 7000)->firstOrFail()), 'Nobody moved.');
    }

    public function test_a_time_after_the_duty_still_falls_back_and_says_so(): void
    {
        $this->pushedQueue();

        $asked = $this->add('late', 1, ['requested_time' => '15:00']);

        $asked->assertStatus(409);
        $this->assertSame(['moved_to_next_available'], $asked->json('errors.details.adjustments'));
    }

    public function test_no_appointment_ever_moves_earlier_because_of_a_typed_booking(): void
    {
        [$six, $seven] = $this->pushedQueue();
        $before = [$this->shown($six), $this->shown($seven)];

        $this->add('typed', 1, ['requested_time' => '10:00'])->assertCreated();

        $this->assertSame($before, [$this->shown($six), $this->shown($seven)]);
        $this->assertSame(6, $six->fresh()->queue_number);
        $this->assertSame(7, $seven->fresh()->queue_number);
    }
}

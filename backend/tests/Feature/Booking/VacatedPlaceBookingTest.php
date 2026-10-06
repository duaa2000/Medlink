<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use App\Services\Visits\VisitStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Scheduling Spec v8 §8.3.2 — booking onto the places that cancelled, no-show
 * and postponed-away appointments left behind.
 *
 * The clock is frozen at 08:00 on the day of a 09:00 duty, so the Daily window
 * (opens two hours before) is open: a staff booking is Daily and may take any
 * available place. It is frozen **before** authenticating, so the API token is
 * issued at the simulated moment.
 */
class VacatedPlaceBookingTest extends TestCase
{
    use RefreshDatabase;

    private const TIMEZONE = 'Asia/Damascus';

    private ClinicStaff $staff;

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow($this->at('08:00'));

        $clinic = Clinic::factory()->create([
            'status' => 'active',
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 120,
            'standard_appointment_duration_minutes' => 15,
            'timezone' => self::TIMEZONE,
        ]);

        $this->staff = ClinicStaff::factory()->create([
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
            'consultation_duration_minutes' => 15,
        ]);

        Auth::forgetGuards();
        $token = app(ApiTokenService::class)
            ->issueFor($this->staff, 'vacated-place-booking-test', '127.0.0.1', ['*'])
            ->accessToken;
        $this->withHeader('Authorization', 'Bearer '.$token);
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

    private function add(string $key, int $n, array $extra = [])
    {
        return $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/staff/sessions/{$this->session->id}/visits", array_merge([
                'phone' => '09'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT),
                'attendee_name' => "مريض {$n}",
            ], $extra));
    }

    /** Positions 1-3 at 09:00, 09:15 and 09:30. */
    private function fillFirstThreePositions(): void
    {
        foreach (['09:00', '09:15', '09:30'] as $i => $time) {
            $this->add("fill-{$i}", $i + 1, ['requested_time' => $time])->assertCreated();
        }
    }

    private function cancel(Visit $visit): void
    {
        app(VisitStatusService::class)->cancelByStaff($visit, $this->staff, 'اعتذر المريض', Carbon::now());
    }

    private function resolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));
    }

    public function test_a_no_time_booking_takes_the_vacated_position_and_its_own_number(): void
    {
        $this->fillFirstThreePositions();

        $leaving = Visit::query()->where('sort_key', 2000)->firstOrFail();
        $this->assertSame(2, $leaving->queue_number);
        $this->cancel($leaving);

        $this->add('reuse', 9)->assertCreated();

        $occupant = Visit::query()->where('status', 'booked')->where('sort_key', 2000)->firstOrFail();
        $this->assertSame(2, $occupant->queue_number, 'The place\'s own number goes to its next occupant.');

        $leaving->refresh();
        $this->assertSame('cancelled', $leaving->status);
        $this->assertSame(2000, $leaving->sort_key, 'The record keeps the key as the memory of the place.');
        $this->assertNull($leaving->queue_number, 'A vacated appointment holds no number.');
    }

    public function test_reusing_a_vacated_place_moves_nobody_else(): void
    {
        $this->fillFirstThreePositions();

        $others = Visit::query()->whereIn('sort_key', [1000, 3000])->get();
        $leaving = Visit::query()->where('sort_key', 2000)->firstOrFail();
        $this->cancel($leaving);

        $timesBefore = $others->mapWithKeys(fn (Visit $v) => [$v->id => $this->resolver()->forVisit($v->fresh())?->toIso8601String()]);
        $numbersBefore = $others->mapWithKeys(fn (Visit $v) => [$v->id => $v->queue_number]);

        $this->add('reuse', 9)->assertCreated();

        foreach ($others as $visit) {
            $fresh = $visit->fresh();
            $this->assertSame($timesBefore[$visit->id], $this->resolver()->forVisit($fresh)?->toIso8601String(), 'Nobody moves (§12.6, §13).');
            $this->assertSame($numbersBefore[$visit->id], $fresh->queue_number, 'Nobody is renumbered.');
        }
    }

    public function test_a_staff_booking_with_no_time_takes_a_vacated_insertion_and_stays_unnumbered(): void
    {
        $this->fillFirstThreePositions();

        // 09:15 is inside position 2, with position 3 right behind it: an
        // insertion between them, published later than typed, so it is confirmed.
        $this->add('insert', 4, ['requested_time' => '09:15', 'confirm_schedule_drift' => true])->assertCreated();
        $insertion = Visit::query()->where('sort_key', 2500)->firstOrFail();
        $this->assertNull($insertion->queue_number);

        $this->cancel($insertion);

        $this->add('reuse-insertion', 5)->assertCreated();

        $occupant = Visit::query()->where('status', 'booked')->where('sort_key', 2500)->firstOrFail();
        $this->assertNull($occupant->queue_number, 'An insertion has no number of its own (§8.5).');
        $this->assertSame(1, Visit::query()->where('sort_key', 2500)->where('status', 'booked')->count());
    }

    public function test_a_booking_that_must_be_numbered_never_takes_a_vacated_insertion(): void
    {
        $this->fillFirstThreePositions();
        $this->add('insert', 4, ['requested_time' => '09:15', 'confirm_schedule_drift' => true])->assertCreated();
        $this->cancel(Visit::query()->where('sort_key', 2500)->firstOrFail());

        $visit = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $this->session->id,
            patient: Patient::factory()->create(),
            attendeeName: 'مريض مؤجل',
            bookedByStaff: $this->staff,
            mustReceiveQueueNumber: true,
        ));

        $this->assertNotSame(2500, $visit->sort_key);
        $this->assertNotNull($visit->queue_number, 'A postponed patient always receives a new number (§11a.1).');
        $this->assertSame(4, $visit->queue_number);
    }

    public function test_the_confirmation_for_a_vacated_insertion_shows_the_time_it_will_publish(): void
    {
        $this->fillFirstThreePositions();
        $this->add('insert', 4, ['requested_time' => '09:15', 'confirm_schedule_drift' => true])->assertCreated();
        $this->cancel(Visit::query()->where('sort_key', 2500)->firstOrFail());

        // 14:00 is outside the duty's positions, so the booking is moved to the
        // next available place — here the vacated insertion — and says so.
        $first = $this->add('typed-outside', 5, ['requested_time' => '14:00']);

        $first->assertStatus(409);
        $this->assertSame('SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', $first->json('errors.code'));
        $this->assertSame(['moved_to_next_available'], $first->json('errors.details.adjustments'));
        $this->assertSame(
            '09:30',
            Carbon::parse($first->json('errors.details.placement_time'))->setTimezone(self::TIMEZONE)->format('H:i'),
        );

        $this->add('typed-outside-confirmed', 5, [
            'requested_time' => '14:00',
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $first->json('errors.details.placement_time'),
        ])->assertCreated();

        $visit = Visit::query()->where('status', 'booked')->where('sort_key', 2500)->firstOrFail();
        $this->assertNull($visit->requested_slot_time, 'The typed time was not what was placed, so none is stored.');
    }

    public function test_a_second_cancellation_on_a_reused_place_keeps_one_occupant_per_place(): void
    {
        $this->fillFirstThreePositions();

        $first = Visit::query()->where('sort_key', 2000)->firstOrFail();
        $this->cancel($first);
        $this->add('reuse-1', 9)->assertCreated();

        $occupant = Visit::query()->where('status', 'booked')->where('sort_key', 2000)->firstOrFail();
        $this->cancel($occupant);
        $this->add('reuse-2', 10)->assertCreated();

        $this->assertSame(3, Visit::query()->where('sort_key', 2000)->count());
        $this->assertSame(1, Visit::query()->where('sort_key', 2000)->where('status', 'booked')->count());
        $this->assertSame(
            2,
            Visit::query()->where('sort_key', 2000)->where('status', 'booked')->value('queue_number'),
            'Number 2 belongs to the place, not to whoever held it before.',
        );
        $this->assertSame(2, Visit::query()->where('sort_key', 2000)->whereNull('queue_number')->count());
    }
}

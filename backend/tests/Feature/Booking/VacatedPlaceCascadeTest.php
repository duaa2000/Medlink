<?php

namespace Tests\Feature\Booking;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use App\Services\Visits\VisitStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Scheduling Spec v8 §8.3.2, §12.2a — a vacated place is one rank that keeps
 * holding one consultation duration until somebody takes it.
 *
 * Every case runs a started session, planned 09:00, 15-minute consultations,
 * with the clock frozen at 10:00 and the patient in the room an hour into a
 * 15-minute slot — the situation in which a vacated place matters, because the
 * queue is running behind its grid and every rank is pushed by the one before.
 */
class VacatedPlaceCascadeTest extends TestCase
{
    use RefreshDatabase;

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow($this->at('10:00'));

        $clinic = Clinic::factory()->create(['timezone' => 'Asia/Damascus']);

        $this->session = SessionVisit::factory()->forClinic($clinic)->create();
        $this->session->forceFill([
            'session_date' => Carbon::today('Asia/Damascus')->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'consultation_duration_minutes' => 15,
            'status' => 'open',
            'max_patients' => 8,
            // ->utc(): the datetime cast stores the digits the instance shows,
            // so a clinic-timezone instance would be read back three hours off.
            'actual_started_at' => $this->at('09:00')->utc(),
            'accumulated_delay_seconds' => 0,
        ])->save();
        $this->session = $this->session->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse(Carbon::today('Asia/Damascus')->toDateString().' '.$time, 'Asia/Damascus');
    }

    private function visit(int $key, string $status = 'booked', array $attributes = []): Visit
    {
        return Visit::factory()->forSession($this->session)->create(array_merge([
            'sort_key' => $key,
            'queue_number' => intdiv($key, 1000),
            'status' => $status,
        ], $attributes));
    }

    private function inRoom(int $key = 1000): Visit
    {
        return $this->visit($key, 'in_progress', ['started_at' => $this->at('09:00')]);
    }

    /** Expected Time as "H:i" in the clinic's timezone, or null when none is published. */
    private function expected(Visit $visit): ?string
    {
        $resolver = new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))
            ?->timezone('Asia/Damascus')
            ->format('H:i');
    }

    public function test_a_vacated_place_holds_one_duration_so_nobody_behind_it_moves(): void
    {
        $this->inRoom();
        $hole = $this->visit(2000);
        $behind = $this->visit(3000);

        // The room has run past its own slot, so every later rank follows `now`:
        // 10:00 for the second place, 10:15 for the third.
        $this->assertSame('10:00', $this->expected($hole));
        $this->assertSame('10:15', $this->expected($behind));

        $hole->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $this->assertNull($this->expected($hole), 'A vacated appointment publishes no time.');
        $this->assertSame('10:15', $this->expected($behind), 'The place still holds its duration: nobody advances (§12.6, §13).');
    }

    public function test_rows_sharing_one_place_are_one_rank_not_several(): void
    {
        $this->inRoom();
        $firstCancelled = $this->visit(2000, 'cancelled');
        $secondCancelled = $this->visit(2000, 'cancelled');
        $behind = $this->visit(3000);

        $this->assertNull($firstCancelled->fresh()->queue_number);
        $this->assertNull($secondCancelled->fresh()->queue_number);

        // Counting each row as a rank would have pushed this to 10:30 (or 10:45).
        $this->assertSame('10:15', $this->expected($behind));
    }

    public function test_taking_a_vacated_place_changes_nobody_elses_time(): void
    {
        $this->inRoom();
        $this->visit(2000, 'cancelled');
        $behind = $this->visit(3000);

        $before = $this->expected($behind);

        $occupant = $this->visit(2000, 'booked');

        $this->assertSame('10:00', $this->expected($occupant));
        $this->assertSame($before, $this->expected($behind), 'Reusing a hole moves nobody (§8.3.2).');
        $this->assertSame(2, $occupant->fresh()->queue_number);
    }

    public function test_a_second_vacated_row_behind_a_reused_place_still_counts_once(): void
    {
        $this->inRoom();
        $this->visit(2000, 'cancelled');
        $occupant = $this->visit(2000, 'booked');
        $this->visit(2000, 'cancelled');
        $behind = $this->visit(3000);

        $this->assertSame('10:00', $this->expected($occupant));
        $this->assertSame('10:15', $this->expected($behind));
    }

    public function test_a_vacated_insertion_is_treated_like_any_other_vacated_place(): void
    {
        $this->inRoom();
        $insertion = $this->visit(1500, 'booked', ['queue_number' => null]);
        $behind = $this->visit(2000);

        // Rank 1 is the room (finishes 10:00 because it overran), the insertion
        // has no slot of its own and starts when the room frees: 10:00, then
        // 10:15 for the place behind it.
        $this->assertSame('10:00', $this->expected($insertion));
        $this->assertSame('10:15', $this->expected($behind));

        $insertion->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $this->assertSame('10:15', $this->expected($behind), 'A cancelled insertion keeps holding its duration too.');
    }

    public function test_a_place_taken_over_is_never_published_earlier_than_the_hole_was(): void
    {
        // A directed claim at 10:40 on the third place: its literal time is its
        // baseline, which the later route (c) occupant must not undercut.
        $this->inRoom();
        $directed = $this->visit(3000, 'booked', ['requested_slot_time' => $this->at('10:40')->utc()]);

        $this->assertSame('10:40', $this->expected($directed));

        $directed->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);
        $behind = $this->visit(4000);
        $holeEnds = $this->expected($behind);

        $occupant = $this->visit(3000, 'booked');

        $this->assertSame('10:40', $this->expected($occupant), 'The occupant keeps at least the hole\'s own baseline.');
        $this->assertSame($holeEnds, $this->expected($behind));
    }

    public function test_cancelling_through_the_service_advances_nobody_and_releases_the_number(): void
    {
        $this->inRoom();
        $leaving = $this->visit(2000);
        $behind = $this->visit(3000);

        $times = [$this->expected($behind)];

        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $this->session->clinic_id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        app(VisitStatusService::class)->cancelByStaff($leaving, $staff, 'اعتذر المريض', Carbon::now());

        $leaving = $leaving->fresh();
        $this->assertSame('cancelled', $leaving->status);
        $this->assertNull($leaving->queue_number, 'The number returns to the place.');
        $this->assertSame(2000, $leaving->sort_key, 'The key stays as the memory of the place.');

        $this->assertSame($times, [$this->expected($behind)]);
        $this->assertSame(3, $behind->fresh()->queue_number, 'Nobody else is renumbered.');
    }

    /**
     * Spec §8.3.2 item 9 — vacating a place makes it available to the next
     * booking, so a cancellation takes the session's row lock before it touches
     * the visit, the same order booking creation uses.
     */
    public function test_a_cancellation_locks_the_session_before_the_visit(): void
    {
        $this->inRoom();
        $leaving = $this->visit(2000);

        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $this->session->clinic_id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $locks = [];
        DB::listen(static function ($query) use (&$locks): void {
            if (str_contains($query->sql, 'for update')) {
                $locks[] = str_contains($query->sql, 'from `session_visits`') ? 'session' : (str_contains($query->sql, 'from `visits`') ? 'visit' : 'other');
            }
        });

        app(VisitStatusService::class)->cancelByStaff($leaving, $staff, 'اعتذر المريض', Carbon::now());

        $this->assertContains('session', $locks);
        $this->assertContains('visit', $locks);
        $this->assertLessThan(
            array_search('visit', $locks, true),
            array_search('session', $locks, true),
            'The session row lock must come first.',
        );
    }

    public function test_a_no_show_releases_its_number_keeps_its_place_and_advances_nobody(): void
    {
        $this->inRoom();
        $absent = $this->visit(2000);
        $behind = $this->visit(3000);

        $before = $this->expected($behind);

        app(VisitStatusService::class)->updateStatus($absent, 'no_show');

        $absent = $absent->fresh();
        $this->assertSame('no_show', $absent->status);
        $this->assertNull($absent->queue_number);
        $this->assertSame(2000, $absent->sort_key);

        $this->assertSame($before, $this->expected($behind), 'A no-show advances nobody (§11, §13).');
        $this->assertSame(3, $behind->fresh()->queue_number);
    }

    public function test_the_current_patient_marked_no_show_gives_up_the_number_too(): void
    {
        $room = $this->inRoom();

        app(VisitStatusService::class)->updateStatus($room, 'no_show');

        $room = $room->fresh();
        $this->assertNull($room->queue_number);
        $this->assertSame(1000, $room->sort_key);
    }
}

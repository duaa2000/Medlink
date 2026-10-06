<?php

namespace Tests\Feature\Visits;

use App\Enums\VisitStatus;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Scheduling Spec v11 §10 — a patient examined out of turn releases the place
 * they held while staying `in_progress`.
 *
 * The `Visit` model and the generated `holds_place` column are the two places
 * that say what a released place means, so no path can release one and forget
 * the number, and the database — not only the application — lets the next
 * booking take the same key.
 */
class ReleasedPlaceTest extends TestCase
{
    use RefreshDatabase;

    private SessionVisit $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = SessionVisit::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function visit(string $status = 'booked', int $position = 1, array $extra = []): Visit
    {
        return Visit::factory()->forSession($this->session)->create(array_merge([
            'queue_number' => $position,
            'sort_key' => $position * 1000,
            'status' => $status,
        ], $extra));
    }

    // ------------------------------------------------------------------ the model

    public function test_releasing_a_place_clears_the_number_and_keeps_the_key(): void
    {
        $visit = $this->visit('in_progress', 4);

        $visit->place_released_at = now();
        $visit->save();

        $visit->refresh();
        $this->assertNull($visit->queue_number);
        $this->assertSame(4000, $visit->sort_key, 'The key stays as the memory of the place.');
        $this->assertSame('in_progress', $visit->status);
    }

    public function test_an_ordinary_update_keeps_the_number(): void
    {
        $visit = $this->visit('booked', 4);

        $visit->update(['status' => 'in_progress', 'started_at' => now()]);

        $this->assertSame(4, $visit->fresh()->queue_number);
        $this->assertNull($visit->fresh()->place_released_at);
    }

    public function test_a_row_created_already_released_holds_no_number(): void
    {
        $visit = Visit::factory()->forSession($this->session)->placeReleased()->create(['sort_key' => 5000]);

        $this->assertNull($visit->fresh()->queue_number);
        $this->assertNotNull($visit->fresh()->place_released_at);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: bool}>
     */
    public static function placeOccupancy(): array
    {
        return [
            'waiting' => ['booked', false, true],
            'late' => ['deferred', false, true],
            'in the room' => ['in_progress', false, true],
            'finished' => ['completed', false, true],
            'cancelled' => ['cancelled', false, false],
            'no show' => ['no_show', false, false],
            'in the room, place released' => ['in_progress', true, false],
            'finished, place released' => ['completed', true, false],
        ];
    }

    #[DataProvider('placeOccupancy')]
    public function test_a_row_holds_its_place_unless_it_left_it(string $status, bool $released, bool $holds): void
    {
        $visit = $this->visit($status, 2, $released ? ['place_released_at' => now()] : []);

        $this->assertSame($holds, $visit->fresh()->holdsItsPlace());

        // The database says the same thing the model does.
        $this->assertSame(
            $holds ? 1 : null,
            DB::table('visits')->where('id', $visit->id)->value('holds_place'),
        );
    }

    public function test_the_waiting_statuses_are_exactly_those_that_can_be_examined(): void
    {
        $this->assertSame(['booked', 'deferred', 'called'], VisitStatus::waiting());
        $this->assertSame([], array_intersect(VisitStatus::waiting(), VisitStatus::terminal()));
        $this->assertSame([], array_diff(VisitStatus::waiting(), VisitStatus::nonTerminal()));
    }

    // ---------------------------------------------------------------- the database

    public function test_a_key_has_one_occupant_until_its_place_is_released(): void
    {
        $this->visit('booked', 3);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->visit('booked', 3, ['queue_number' => 99]);
    }

    public function test_the_next_booking_may_share_the_key_of_a_released_place(): void
    {
        $released = $this->visit('in_progress', 3, ['place_released_at' => now()]);

        $occupant = $this->visit('booked', 3);

        $this->assertSame(3000, $released->fresh()->sort_key);
        $this->assertSame(3000, $occupant->fresh()->sort_key);
        $this->assertSame(3, $occupant->fresh()->queue_number, 'The number returns to the place.');
    }

    public function test_a_released_place_still_has_only_one_live_occupant(): void
    {
        $this->visit('in_progress', 3, ['place_released_at' => now()]);
        $this->visit('booked', 3);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->visit('booked', 3, ['queue_number' => 98]);
    }

    public function test_the_patient_in_the_room_still_blocks_a_duplicate_of_themselves(): void
    {
        // `is_live` — not `holds_place` — guards one booking per attendee per
        // session (Spec §4.1): being examined out of turn must not open a door
        // for the same attendee to be booked again.
        $first = $this->visit('in_progress', 3, [
            'attendee_name_normalized' => 'سامر',
            'place_released_at' => now(),
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        Visit::factory()->forSession($this->session)->create([
            'clinic_patient_id' => $first->clinic_patient_id,
            'attendee_name_normalized' => 'سامر',
            'sort_key' => 4000,
            'queue_number' => 4,
        ]);
    }

    // ---------------------------------------------------------- expected time

    private function resolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(app(ExpectedTimeCalculator::class), app(SessionSchedule::class));
    }

    private function runningSession(): void
    {
        $timezone = $this->session->clinic?->timezone ?: config('app.timezone');
        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' 09:20:00', $timezone));

        $this->session->forceFill([
            'session_date' => Carbon::today($timezone)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'consultation_duration_minutes' => 15,
            'status' => 'open',
            'max_patients' => 20,
            'actual_started_at' => Carbon::parse(Carbon::today($timezone)->toDateString().' 09:00:00', $timezone)->utc(),
        ])->save();
        $this->session = $this->session->fresh();
    }

    public function test_a_patient_who_released_their_place_publishes_no_expected_time(): void
    {
        $this->runningSession();
        $released = $this->visit('in_progress', 3, ['started_at' => now()->utc(), 'place_released_at' => now()]);

        $this->assertNull($this->resolver()->forVisit($released->fresh(['sessionVisit.clinic'])));
    }

    public function test_the_next_occupant_of_a_released_place_is_published_at_the_places_own_time(): void
    {
        $this->runningSession();
        $this->visit('in_progress', 3, ['started_at' => now()->utc(), 'place_released_at' => now()]);
        $occupant = $this->visit('booked', 3);

        $shown = $this->resolver()->forVisit($occupant->fresh(['sessionVisit.clinic']));

        // The room is held until 09:35 and the place's slot is 09:30: pushed to
        // the moment the doctor is free, not published at the slot.
        $this->assertSame('09:35', $shown->timezone($this->session->clinic?->timezone ?: config('app.timezone'))->format('H:i'));
    }

    public function test_a_released_row_and_its_occupant_are_one_rank_not_two(): void
    {
        $this->runningSession();
        $this->visit('in_progress', 3, ['started_at' => now()->utc(), 'place_released_at' => now()]);
        $this->visit('booked', 3);
        $behind = $this->visit('booked', 4);

        // 09:30 slot pushed to 09:35, then one duration for the one place: 09:50.
        // Counting both rows as ranks would have put the next one at 10:05.
        $shown = $this->resolver()->forVisit($behind->fresh(['sessionVisit.clinic']));

        $this->assertSame('09:50', $shown->timezone($this->session->clinic?->timezone ?: config('app.timezone'))->format('H:i'));
    }
}

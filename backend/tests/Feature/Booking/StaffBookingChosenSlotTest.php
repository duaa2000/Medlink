<?php

namespace Tests\Feature\Booking;

use App\Http\Requests\Api\V1\Patient\StoreVisitRequest;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Booking\Concerns\BuildsReferenceSession;
use Tests\TestCase;

/**
 * Scheduling Spec v12 §8.4, route (c′) — a staff booking that names one of the
 * offered places with `slot_key`.
 *
 * Uses the reference session described on `BuildsReferenceSession`.
 */
class StaffBookingChosenSlotTest extends TestCase
{
    use BuildsReferenceSession;
    use RefreshDatabase;

    // ------------------------------------------------------------- the three kinds

    public function test_a_chosen_vacated_place_hands_over_its_own_number_key_and_time(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $response = $this->book('vacated', 1, ['slot_key' => 5000])->assertCreated();

        $response->assertJsonPath('data.queue_number', 5)
            ->assertJsonPath('data.internal_queue_number', 5000)
            ->assertJsonPath('data.status', 'booked')
            ->assertJsonPath('data.booking_channel', 'daily')
            ->assertJsonPath('data.is_over_capacity', false);
        $this->assertSame('09:40', $this->clock($response->json('data.expected_time')));
    }

    public function test_a_chosen_first_empty_slot_takes_its_own_position(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $response = $this->book('first-empty', 1, ['slot_key' => 7000])->assertCreated();

        $response->assertJsonPath('data.queue_number', 7)->assertJsonPath('data.internal_queue_number', 7000);
        $this->assertSame('10:00', $this->clock($response->json('data.expected_time')));

        $this->assertSame('10:10', $this->expected(Visit::query()->where('sort_key', 8000)->firstOrFail()), 'p8 does not move.');
    }

    public function test_a_chosen_end_of_the_queue_takes_the_position_after_the_last(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $response = $this->book('end', 1, ['slot_key' => 9000])->assertCreated();

        $response->assertJsonPath('data.queue_number', 9)->assertJsonPath('data.internal_queue_number', 9000);
        $this->assertSame('10:20', $this->clock($response->json('data.expected_time')));
    }

    public function test_a_place_the_list_did_not_show_may_still_be_chosen_while_it_is_offered(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        // p10 is neither the first empty slot nor the end — but it is a place a
        // booking may take, and a list that changed meanwhile must not refuse it.
        $this->book('unlisted', 1, ['slot_key' => 10000])->assertCreated()->assertJsonPath('data.queue_number', 10);
    }

    // ------------------------------------------------- what a chosen place must not do

    public function test_choosing_a_place_renumbers_nobody_and_moves_nobody_earlier(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $others = Visit::query()->orderBy('sort_key')->get();
        $numbersBefore = $others->mapWithKeys(fn (Visit $visit): array => [$visit->id => $visit->queue_number])->all();
        $timesBefore = $others->mapWithKeys(fn (Visit $visit): array => [$visit->id => $this->expected($visit)])->all();

        $this->book('stable', 1, ['slot_key' => 5000])->assertCreated();

        foreach ($others as $visit) {
            $this->assertSame($numbersBefore[$visit->id], $visit->fresh()->queue_number, "Visit {$visit->id} was renumbered.");

            if ($timesBefore[$visit->id] !== null) {
                $this->assertGreaterThanOrEqual($timesBefore[$visit->id], $this->expected($visit), "Visit {$visit->id} moved earlier.");
            }
        }
    }

    public function test_the_classification_is_never_forced_to_daily(): void
    {
        // 08:00, window opens 08:30: a staff booking is `advance` wherever it sits.
        $this->referenceSession('08:00', ['advance_booking_quota' => 6], ['daily_booking_opens_minutes_before' => 30], started: false);

        $this->book('advance', 1, ['slot_key' => 1000])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');
    }

    // ------------------------------------------------------------------ the inputs

    public function test_a_chosen_place_and_a_typed_time_exclude_each_other(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $before = Visit::query()->count();

        $this->book('both', 1, ['slot_key' => 9000, 'requested_time' => '10:20'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'VALIDATION_FAILED');

        $this->assertSame($before, Visit::query()->count());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidKeys(): array
    {
        return [
            'zero' => [0],
            'negative' => [-5000],
            'text' => ['abc'],
            'fractional' => [5000.5],
            'absurdly large' => [9223372036854775807],
        ];
    }

    #[DataProvider('invalidKeys')]
    public function test_a_malformed_key_is_a_validation_error(mixed $key): void
    {
        $this->referenceSession();

        $this->book('malformed', 1, ['slot_key' => $key])->assertStatus(422);
    }

    public function test_a_typed_time_and_the_automatic_placement_are_unchanged(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $this->book('typed', 1, ['requested_time' => '10:00'])
            ->assertCreated()
            ->assertJsonPath('data.internal_queue_number', 7000);

        $this->book('automatic', 2)
            ->assertCreated()
            ->assertJsonPath('data.internal_queue_number', 5000);
    }

    // ------------------------------------------------------------- a place that is gone

    /**
     * @return array<string, array{int}>
     */
    public static function keysThatAreNotPlaces(): array
    {
        return [
            'a place a live visit holds' => [4000],
            'a place whose time has passed' => [2000],
            'a key that is not a place' => [1234],
            'a key past every position' => [99000],
        ];
    }

    #[DataProvider('keysThatAreNotPlaces')]
    public function test_a_key_that_is_not_an_available_place_is_refused_and_nothing_is_created(int $key): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $before = Visit::query()->count();

        $this->book('gone', 1, ['slot_key' => $key])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SLOT_NO_LONGER_AVAILABLE');

        $this->assertSame($before, Visit::query()->count());
    }

    public function test_a_place_taken_meanwhile_is_refused_and_the_fresh_list_moves_on(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $this->assertSame(5000, array_key_first($this->offered()));

        // Someone else — a patient, another employee — takes the nearest place.
        $this->book('someone-else', 1)->assertCreated()->assertJsonPath('data.internal_queue_number', 5000);

        $this->book('too-late', 2, ['slot_key' => 5000])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SLOT_NO_LONGER_AVAILABLE');

        $this->assertSame([7000 => '10:00', 9000 => '10:20'], $this->offered());
    }

    public function test_a_place_whose_time_has_passed_is_refused(): void
    {
        $this->referenceSession('09:20');
        $this->visit(1000, 'completed', ['started_at' => $this->at('09:00')->utc(), 'ended_at' => $this->at('09:09')->utc()]);
        $this->visit(2000, 'cancelled');
        $this->visit(3000, 'completed', ['started_at' => $this->at('09:21')->utc(), 'ended_at' => $this->at('09:30')->utc()]);
        $this->visit(4000, 'completed', ['started_at' => $this->at('09:31')->utc(), 'ended_at' => $this->at('09:40')->utc()]);
        $this->visit(5000, 'cancelled');
        $this->visit(6000);

        $this->assertArrayHasKey(5000, $this->offered(), 'Offered while its 09:40 is still ahead.');

        // 09:41: the place's published time has gone.
        Carbon::setTestNow($this->at('09:41'));

        $this->book('elapsed', 1, ['slot_key' => 5000])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SLOT_NO_LONGER_AVAILABLE');

        $this->assertArrayNotHasKey(5000, $this->offered());
    }

    public function test_a_key_that_belongs_to_another_session_is_never_honoured(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $other = SessionVisit::factory()->forClinic($this->session->clinic)->create();
        $other->forceFill([
            'session_date' => Carbon::today(self::TIMEZONE)->toDateString(),
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'consultation_duration_minutes' => 10,
            'status' => 'open',
            'max_patients' => 6,
            'advance_booking_quota' => 6,
        ])->save();

        // 5000 is a vacated place in the reference session and an ordinary,
        // unclaimed position in the other. It must be judged by the route's session.
        $created = $this->book('route-session', 1, ['slot_key' => 5000], $other->fresh())->assertCreated();

        $visit = Visit::query()->findOrFail($created->json('data.id'));

        $this->assertSame($other->id, $visit->session_visit_id);
        $this->assertSame(5000, $visit->sort_key);
        $this->assertSame(0, Visit::query()->where('session_visit_id', $this->session->id)->where('attendee_name', 'مريض 1')->count());
    }

    // -------------------------------------------------- the vacated insertion place

    public function test_a_vacated_insertion_place_stays_unnumbered_and_uses_up_no_cap(): void
    {
        $this->referenceSession('08:00', started: false);
        $this->visit(1000);
        $this->visit(1500, 'cancelled');
        $this->visit(2000);

        $this->book('insertion', 1, ['slot_key' => 1500])
            ->assertCreated()
            ->assertJsonPath('data.queue_number', null)
            ->assertJsonPath('data.internal_queue_number', 1500);

        $this->assertSame(
            1,
            Visit::query()->where('session_visit_id', $this->session->id)->where('sort_key', '>', 1000)->where('sort_key', '<', 2000)
                ->distinct()->count('sort_key'),
            'No new key was issued, so the 3-per-gap cap is untouched.',
        );
    }

    // ---------------------------------------------------------- confirmations that stay

    public function test_a_place_that_takes_the_session_over_capacity_asks_first(): void
    {
        $this->referenceSession(sessionOverrides: ['max_patients' => 3]);
        $this->visit(1000);
        // Examined out of turn: the place is released but the seat is still taken.
        $this->visit(2000, 'in_progress', [
            'started_at' => $this->at('09:20')->utc(),
            'place_released_at' => $this->at('09:20')->utc(),
        ]);
        $this->visit(3000);

        $this->assertArrayHasKey(2000, $this->offered());

        $this->book('over', 1, ['slot_key' => 2000])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'OVER_CAPACITY_CONFIRMATION_REQUIRED');

        $this->book('over', 1, ['slot_key' => 2000, 'confirm_over_capacity' => true])
            ->assertCreated()
            ->assertJsonPath('data.is_over_capacity', true);
    }

    public function test_an_extra_appointment_is_confirmed_because_the_list_does_not_explain_it(): void
    {
        $this->referenceSession(sessionOverrides: ['max_patients' => 3]);
        $this->visit(1000);
        $this->visit(2000);
        $this->visit(3000);

        $asked = $this->book('extra', 1, ['slot_key' => 4000, 'confirm_over_capacity' => true]);

        $asked->assertStatus(409)->assertJsonPath('errors.code', 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED');
        $this->assertSame(['extra_appointment_on_duty'], $asked->json('errors.details.adjustments'));
        $this->assertSame(3, Visit::query()->count(), 'Nothing is created before the confirmation.');

        $this->book('extra', 1, [
            'slot_key' => 4000,
            'confirm_over_capacity' => true,
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $asked->json('errors.details.placement_time'),
        ])
            ->assertCreated()
            ->assertJsonPath('data.queue_number', 4)
            ->assertJsonPath('data.internal_queue_number', 4000);
    }

    public function test_an_advance_booking_past_the_quota_is_confirmed_and_stays_advance(): void
    {
        $this->referenceSession(sessionOverrides: [
            'session_date' => Carbon::today(self::TIMEZONE)->addDay()->toDateString(),
            'advance_booking_quota' => 1,
            'max_patients' => 6,
        ], started: false);
        $this->visit(1000, 'booked', ['booking_channel' => 'advance']);

        $key = array_key_first($this->offered());

        $this->book('quota', 1, ['slot_key' => $key])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED');

        $this->book('quota', 1, ['slot_key' => $key, 'confirm_advance_quota' => true])
            ->assertCreated()
            ->assertJsonPath('data.booking_channel', 'advance');
    }

    public function test_an_advance_booking_that_starts_after_the_planned_end_is_confirmed(): void
    {
        // 09:00–10:00 and 10-minute slots: position 8 starts at 10:10, past the end.
        $this->referenceSession(sessionOverrides: [
            'session_date' => Carbon::today(self::TIMEZONE)->addDay()->toDateString(),
            'end_time' => '10:00:00',
            'advance_booking_quota' => 12,
            'max_patients' => 12,
        ], started: false);

        $asked = $this->book('window', 1, ['slot_key' => 8000]);

        $asked->assertStatus(409)->assertJsonPath('errors.code', 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED');
        $this->assertSame(['outside_advance_window'], $asked->json('errors.details.adjustments'));

        $this->book('window', 1, [
            'slot_key' => 8000,
            'confirm_schedule_drift' => true,
            'confirmed_placement_time' => $asked->json('errors.details.placement_time'),
        ])->assertCreated()->assertJsonPath('data.internal_queue_number', 8000);
    }

    // ------------------------------------------------------------------ idempotency

    public function test_a_retry_with_the_same_key_returns_the_original_booking(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $first = $this->book('retry', 1, ['slot_key' => 9000])->assertCreated();
        $again = $this->book('retry', 1, ['slot_key' => 9000])->assertCreated();

        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, Visit::query()->where('sort_key', 9000)->count());
    }

    public function test_the_same_key_with_a_different_place_is_a_conflict(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $this->book('same-key', 1, ['slot_key' => 9000])->assertCreated();

        $this->book('same-key', 1, ['slot_key' => 7000])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CONFLICT');
    }

    // ------------------------------------------------------------------ authorization

    public function test_another_clinics_staff_cannot_book_into_the_session(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $outsider = ClinicStaff::factory()->create([
            'clinic_id' => Clinic::factory()->create(['status' => 'active', 'timezone' => self::TIMEZONE])->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->authenticateAs($outsider);

        $before = Visit::query()->count();

        $this->book('outsider', 1, ['slot_key' => 9000])->assertForbidden();

        $this->assertSame($before, Visit::query()->count());
    }

    public function test_a_patient_cannot_name_a_place(): void
    {
        $this->assertSame(
            ['prohibited'],
            (new StoreVisitRequest)->rules()['slot_key'] ?? null,
            'The patient booking request must name slot_key as a prohibited field.',
        );
    }
}

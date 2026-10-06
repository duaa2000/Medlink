<?php

namespace Tests\Feature\Booking;

use App\Enums\DistributionLabel;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Scheduling\PlacementMapBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Booking\Concerns\BuildsReferenceSession;
use Tests\TestCase;

/**
 * Scheduling Spec v12 §8.4 — `GET /sessions/{id}/available-slots`: the times a
 * staff booking could take, offered to the employee as times only.
 *
 * Uses the reference session described on `BuildsReferenceSession`.
 */
class AvailableSlotsEndpointTest extends TestCase
{
    use BuildsReferenceSession;
    use RefreshDatabase;

    // ------------------------------------------------------------- what is offered

    public function test_it_offers_the_first_empty_slot_the_vacated_places_and_the_end_of_the_queue(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $this->assertSame(
            [5000 => '09:40', 7000 => '10:00', 9000 => '10:20'],
            $this->offered(),
            'p5\'s vacated place, the first never-booked place and the end of the queue — p2\'s place has passed.',
        );
    }

    public function test_the_default_is_the_earliest_entry(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $this->getJson($this->slotsUrl())
            ->assertOk()
            ->assertJsonPath('data.default_slot_key', 5000)
            ->assertJsonPath('data.session_id', $this->session->id);
    }

    public function test_the_payload_is_a_key_and_a_time_and_nothing_that_explains_why(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $data = $this->getJson($this->slotsUrl())->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(['session_id', 'generated_at', 'default_slot_key', 'slots'], array_keys($data));

        foreach ($data['slots'] as $slot) {
            $this->assertEqualsCanonicalizing(['slot_key', 'time'], array_keys($slot));
        }
    }

    public function test_it_uses_the_standard_envelope_and_carries_no_patient_data(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $response = $this->getJson($this->slotsUrl())->assertOk()->assertJsonPath('success', true);

        $this->assertEqualsCanonicalizing(['success', 'message', 'data', 'errors'], array_keys($response->json()));
        $this->assertStringNotContainsString('مريض', $response->getContent());
        $this->assertStringNotContainsString('phone', $response->getContent());
    }

    public function test_an_empty_day_offers_its_first_slot_once(): void
    {
        $this->referenceSession();

        // 09:20 and no delay: positions 1 and 2 (09:00, 09:10) have passed, so
        // position 3 is both the first empty slot and the end of the queue.
        $this->assertSame([3000 => '09:20'], $this->offered());
    }

    public function test_every_vacated_place_still_ahead_is_offered(): void
    {
        $this->referenceSession();
        $this->visit(1000, 'completed', ['started_at' => $this->at('09:00')->utc(), 'ended_at' => $this->at('09:09')->utc()]);
        $this->visit(2000, 'cancelled');
        $this->visit(3000, 'in_progress', ['started_at' => $this->at('09:20')->utc()]);
        $this->visit(4000, 'cancelled');
        $this->visit(5000, 'no_show');
        $this->visit(6000);

        $this->assertSame([4000, 5000, 7000], array_keys($this->offered()));
    }

    public function test_a_place_released_by_an_out_of_turn_examination_is_offered(): void
    {
        $this->referenceSession();
        $this->visit(1000, 'completed', ['started_at' => $this->at('09:00')->utc(), 'ended_at' => $this->at('09:09')->utc()]);
        $this->visit(2000);
        $this->visit(3000);
        // p4 was examined ahead of p2 and p3: in the room, place and number released.
        $this->visit(4000, 'in_progress', [
            'started_at' => $this->at('09:20')->utc(),
            'place_released_at' => $this->at('09:20')->utc(),
        ]);
        $this->visit(5000);

        $this->assertContains(4000, array_keys($this->offered()));
    }

    public function test_a_vacated_insertion_place_is_offered(): void
    {
        $this->referenceSession('08:00', started: false);
        $this->visit(1000);
        $this->visit(1500, 'cancelled', ['requested_slot_time' => $this->at('09:05')->utc()]);
        $this->visit(2000);

        $this->assertContains(1500, array_keys($this->offered()));
    }

    public function test_when_every_position_is_taken_the_extra_appointment_is_the_only_offer(): void
    {
        $this->referenceSession(sessionOverrides: ['max_patients' => 3]);
        $this->visit(1000);
        $this->visit(2000);
        $this->visit(3000);

        $this->assertSame([4000], array_keys($this->offered()));
    }

    // -------------------------------------------- listed time == published time

    /**
     * @return array<string, array{int}>
     */
    public static function referencePlaces(): array
    {
        return [
            'the vacated place' => [5000],
            'the first empty slot' => [7000],
            'the end of the queue' => [9000],
        ];
    }

    #[DataProvider('referencePlaces')]
    public function test_the_listed_time_is_the_time_the_booking_is_published_at(int $key): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $listed = $this->offered()[$key];

        $created = $this->book('parity', 1, ['slot_key' => $key])->assertCreated();

        $this->assertSame($listed, $this->clock($created->json('data.expected_time')));
    }

    public function test_the_listed_time_follows_a_queue_pushed_by_a_patient_in_the_room(): void
    {
        $this->referenceSession();
        // p1 is examined out of turn at 09:20 and holds the room until 09:30; p2
        // and p3 wait, so the cascade pushes them — and whoever books behind.
        $this->visit(1000, 'in_progress', [
            'started_at' => $this->at('09:20')->utc(),
            'place_released_at' => $this->at('09:20')->utc(),
        ]);
        $this->visit(2000);
        $this->visit(3000);

        $offered = $this->offered();
        $key = array_key_first($offered);

        $created = $this->book('pushed', 1, ['slot_key' => $key])->assertCreated();

        $this->assertSame($offered[$key], $this->clock($created->json('data.expected_time')));
    }

    public function test_the_listed_time_follows_a_session_that_has_not_started_and_is_running_late(): void
    {
        // 09:20, planned 09:00, nobody has started: 20 minutes late. A booking
        // made now keeps the time it was promised (Spec §12.3a, v9).
        $this->referenceSession(started: false);
        $this->visit(1000);

        $offered = $this->offered();
        $key = array_key_first($offered);

        $created = $this->book('late', 1, ['slot_key' => $key])->assertCreated();

        $this->assertSame($offered[$key], $this->clock($created->json('data.expected_time')));
    }

    // ----------------------------------------------------------------- the label rule

    public function test_on_the_current_day_every_remaining_place_is_offered_whatever_its_label(): void
    {
        // 08:00, window opens 08:30: a staff booking is classified `advance`, yet
        // today every remaining place is a Daily place (D2). 6 of 18 are Advance-labelled.
        $this->referenceSession('08:00', ['advance_booking_quota' => 6], ['daily_booking_opens_minutes_before' => 30], started: false);

        $offered = $this->offered();

        $this->assertSame(1000, array_key_first($offered), 'The first position, Daily-labelled or not.');

        $firstAdvance = $this->firstPositionLabelled(DistributionLabel::Advance, 18, 6);

        $this->assertNotSame(1, $firstAdvance, 'The fixture must make the first position Daily-labelled.');

        $created = $this->book('today', 1, ['slot_key' => 1000])->assertCreated();

        $this->assertSame('advance', $created->json('data.booking_channel'), 'The list never changes the classification (§7.7).');
        $this->assertSame(1000, $created->json('data.internal_queue_number'));
    }

    public function test_on_a_future_day_an_advance_booking_is_offered_only_the_places_advance_may_take(): void
    {
        $this->referenceSession(sessionOverrides: [
            'session_date' => Carbon::today(self::TIMEZONE)->addDay()->toDateString(),
            'advance_booking_quota' => 6,
        ], started: false);

        $advancePositions = array_map(
            static fn (int $position): int => $position * 1000,
            $this->positionsLabelled(DistributionLabel::Advance, 18, 6),
        );

        foreach (array_keys($this->offered()) as $key) {
            $this->assertContains($key, $advancePositions, "Key {$key} is not an Advance-labelled place.");
        }
    }

    // ------------------------------------------------------- when nothing is offered

    /**
     * @return array<string, array{string}>
     */
    public static function closedStatuses(): array
    {
        return ['paused' => ['paused'], 'completed' => ['completed'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_session_that_takes_no_bookings_offers_nothing(string $status): void
    {
        $this->referenceSession(sessionOverrides: ['status' => $status]);

        $this->getJson($this->slotsUrl())
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE');
    }

    public function test_a_session_whose_day_has_passed_offers_nothing(): void
    {
        $this->referenceSession(sessionOverrides: [
            'session_date' => Carbon::today(self::TIMEZONE)->subDay()->toDateString(),
        ]);

        $this->getJson($this->slotsUrl())->assertStatus(422);
    }

    // ----------------------------------------------------------------- authorization

    public function test_both_roles_may_see_the_offered_times(): void
    {
        $this->referenceSession();

        $doctor = ClinicStaff::factory()->create([
            'clinic_id' => $this->session->clinic_id,
            'role' => 'doctor',
            'status' => 'active',
        ]);

        $this->authenticateAs($doctor);

        $this->getJson($this->slotsUrl())->assertOk();
    }

    public function test_another_clinics_staff_may_not(): void
    {
        $this->referenceSession();

        $outsider = ClinicStaff::factory()->create([
            'clinic_id' => Clinic::factory()->create(['status' => 'active', 'timezone' => self::TIMEZONE])->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->authenticateAs($outsider);

        $this->getJson($this->slotsUrl())->assertForbidden();
    }

    public function test_an_unauthenticated_caller_is_refused(): void
    {
        $this->referenceSession();

        Auth::forgetGuards();
        $this->withoutHeader('Authorization');

        $this->getJson($this->slotsUrl())->assertUnauthorized();
    }

    public function test_a_patient_token_is_refused(): void
    {
        $this->referenceSession();

        $patient = Patient::factory()->create(['phone_verified_at' => now()]);

        Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.app(ApiTokenService::class)
            ->issueFor($patient, 'patient-token', '127.0.0.1', ['*'])
            ->accessToken);

        $this->getJson($this->slotsUrl())->assertUnauthorized();
    }

    public function test_the_list_changes_nothing(): void
    {
        $this->referenceSession();
        $this->referenceQueue();

        $before = Visit::query()->count();

        $this->getJson($this->slotsUrl())->assertOk();
        $this->getJson($this->slotsUrl())->assertOk();

        $this->assertSame($before, Visit::query()->count());
    }

    // -------------------------------------------------------------------- helpers

    /**
     * @return list<int> 1-indexed positions
     */
    private function positionsLabelled(DistributionLabel $label, int $capacity, int $quota): array
    {
        $positions = [];

        foreach (app(PlacementMapBuilder::class)->build($capacity, $quota) as $position => $positionLabel) {
            if ($positionLabel === $label) {
                $positions[] = $position;
            }
        }

        return $positions;
    }

    private function firstPositionLabelled(DistributionLabel $label, int $capacity, int $quota): int
    {
        return $this->positionsLabelled($label, $capacity, $quota)[0];
    }
}

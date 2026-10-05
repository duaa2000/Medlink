<?php

namespace Tests\Feature\Visits;

use App\Events\SessionQueueRecalculated;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacementBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Visits\Concerns\BuildsExaminationScenarios;
use Tests\TestCase;

/**
 * Scheduling Spec v11 §10, §12.2a — "Examine now" on a patient who goes ahead of
 * others: the patient becomes the current one and gives up their place and
 * number, the place becomes reusable, and whoever the consultation overlaps is
 * pushed later.
 *
 * Every case runs the reference queue (see `seedReferenceQueue()`): a session
 * planned 09:00 with 15-minute consultations, the clock frozen at 09:20.
 */
class ExamineNowOutOfTurnTest extends TestCase
{
    use BuildsExaminationScenarios;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScenario();
    }

    // ------------------------------------------------------- in turn / out of turn

    public function test_a_patient_who_is_simply_next_keeps_their_number_and_place(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[3])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress')
            ->assertJsonPath('data.visit.queue_number', 3)
            ->assertJsonPath('data.visit.internal_queue_number', 3000);

        $this->assertNull($queue[3]->fresh()->place_released_at);
        $this->assertSame(3, $queue[3]->fresh()->queue_number);
    }

    public function test_a_patient_who_goes_ahead_of_others_gives_up_their_number_and_place(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[5])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress')
            ->assertJsonPath('data.visit.queue_number', null)
            ->assertJsonPath('data.visit.internal_queue_number', null);

        $released = $queue[5]->fresh();

        $this->assertNull($released->queue_number);
        $this->assertNotNull($released->place_released_at);
        $this->assertNotNull($released->started_at);
        $this->assertSame(5000, $released->sort_key, 'The key stays as the memory of the place.');
        $this->assertSame('in_progress', $released->status);
    }

    public function test_a_late_patient_who_goes_ahead_of_others_also_gives_up_their_place(): void
    {
        $this->visitAt(1);
        $late = $this->visitAt(2, 'deferred');

        $this->examine($late)->assertOk();

        $this->assertNotNull($late->fresh()->place_released_at);
        $this->assertNull($late->fresh()->queue_number);
    }

    public function test_a_late_patient_who_is_first_in_line_keeps_their_place(): void
    {
        $late = $this->visitAt(1, 'deferred');
        $this->visitAt(2);

        $this->examine($late)->assertOk();

        $this->assertNull($late->fresh()->place_released_at);
        $this->assertSame(1, $late->fresh()->queue_number);
    }

    public function test_an_unnumbered_insertion_has_no_number_to_give_up_but_still_releases_its_place(): void
    {
        $this->visitAt(3);
        $insertion = $this->visitAt(3, 'booked', ['sort_key' => 3500, 'queue_number' => null]);

        $this->examine($insertion)->assertOk();

        $insertion->refresh();
        $this->assertNull($insertion->queue_number);
        $this->assertNotNull($insertion->place_released_at);
        $this->assertSame(3500, $insertion->sort_key);
    }

    public function test_an_unnumbered_insertion_examined_in_turn_keeps_its_place(): void
    {
        $insertion = $this->visitAt(3, 'booked', ['sort_key' => 3500, 'queue_number' => null]);
        $this->visitAt(4);

        $this->examine($insertion)->assertOk();

        $this->assertNull($insertion->fresh()->place_released_at);
    }

    public function test_nobody_else_is_renumbered_or_re_keyed(): void
    {
        $queue = $this->seedReferenceQueue();
        $before = Visit::query()->orderBy('id')->get(['id', 'queue_number', 'sort_key', 'status'])
            ->mapWithKeys(fn (Visit $v) => [$v->id => [$v->queue_number, $v->sort_key, $v->status]]);

        $this->examine($queue[5])->assertOk();

        foreach ($before as $id => [$number, $key, $status]) {
            if ($id === $queue[5]->id) {
                continue;
            }

            $row = Visit::query()->findOrFail($id);

            $this->assertSame($number, $row->queue_number, "visit {$id} was renumbered");
            $this->assertSame($key, $row->sort_key, "visit {$id} was re-keyed");
            $this->assertSame($status, $row->status, "visit {$id} changed status");
        }
    }

    // ------------------------------------------------------------- expected times

    public function test_the_published_times_are_the_reference_ones_before_the_examination(): void
    {
        $queue = $this->seedReferenceQueue();
        $times = $this->shownTimes();

        $this->assertSame('09:30', $times[$queue[3]->id]);
        $this->assertSame('09:45', $times[$queue[4]->id]);
        $this->assertSame('10:00', $times[$queue[5]->id]);
        $this->assertSame('10:30', $times[$queue[7]->id]);
        $this->assertSame('10:45', $times[$queue[8]->id]);
    }

    public function test_those_whose_slot_overlaps_the_consultation_are_pushed_and_a_gap_stops_it(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[5])->assertOk();
        $times = $this->shownTimes();

        $this->assertSame('09:35', $times[$queue[3]->id], 'p3 overlaps 09:20–09:35');
        $this->assertSame('09:50', $times[$queue[4]->id], 'p4 follows straight on');
        $this->assertNull($times[$queue[5]->id], 'The patient in the room publishes no time.');
        $this->assertSame('10:30', $times[$queue[7]->id], 'The empty p6 absorbs the lateness.');
        $this->assertSame('10:45', $times[$queue[8]->id], 'The delay never reached p8.');
    }

    public function test_without_a_gap_the_lateness_runs_on_through_the_released_place(): void
    {
        $queue = $this->seedReferenceQueue();
        $six = $this->visitAt(6);

        $this->examine($queue[5])->assertOk();
        $times = $this->shownTimes();

        $this->assertSame('10:20', $times[$six->id]);
        $this->assertSame('10:35', $times[$queue[7]->id]);
        $this->assertSame('10:50', $times[$queue[8]->id]);
    }

    public function test_a_patient_whose_slot_is_later_than_the_consultation_is_untouched(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[3])->assertOk();
        $times = $this->shownTimes();

        // p3 enters in turn at 09:20 (in the room until 09:35 at the earliest);
        // p4's slot, 09:45, is after that, so nobody moves.
        $this->assertSame('09:45', $times[$queue[4]->id]);
        $this->assertSame('10:00', $times[$queue[5]->id]);
    }

    public function test_the_queue_never_shows_a_time_earlier_than_before(): void
    {
        $queue = $this->seedReferenceQueue();
        $before = $this->shownTimes();

        $this->examine($queue[5])->assertOk();
        $after = $this->shownTimes();

        foreach ($before as $id => $time) {
            if ($id === $queue[5]->id || $after[$id] === null) {
                continue;
            }

            $this->assertGreaterThanOrEqual($time, $after[$id], "visit {$id} moved earlier");
        }
    }

    // --------------------------------------------------------- reuse of the place

    public function test_the_next_booking_takes_the_released_place_and_its_number(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $response = $this->addVisit('reuse', 9)->assertCreated();

        $newcomer = Visit::query()->findOrFail($response->json('data.id'));

        $this->assertSame(5000, $newcomer->sort_key, 'The released place is the first empty one still ahead.');
        $this->assertSame(5, $newcomer->queue_number, 'It takes the number the place gave back.');
        $this->assertSame('10:05', $this->shownTimes()[$newcomer->id]);

        $released = $queue[5]->fresh();
        $this->assertNull($released->queue_number, 'The patient in the room does not get it back.');
        $this->assertSame('in_progress', $released->status);
    }

    public function test_taking_the_released_place_moves_nobody_else(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();
        $before = $this->shownTimes();

        $this->addVisit('reuse', 9)->assertCreated();
        $after = $this->shownTimes();

        foreach ([3, 4, 7, 8] as $position) {
            $this->assertSame($before[$queue[$position]->id], $after[$queue[$position]->id]);
        }
    }

    // ---------------------------------------------------------------------- capacity

    public function test_the_patient_in_the_room_still_counts_toward_capacity(): void
    {
        $queue = $this->seedReferenceQueue();
        $count = fn (): int => $this->getJson("/api/v1/staff/sessions/{$this->session->id}")
            ->assertOk()
            ->json('data.capacity.booked_count');

        $this->assertSame(7, $count());

        $this->examine($queue[5])->assertOk();
        $this->assertSame(7, $count(), 'Examining someone out of turn adds and removes nobody.');

        $this->addVisit('extra', 9)->assertCreated();
        $this->assertSame(8, $count(), 'The newcomer is an additional appointment.');
    }

    public function test_the_released_place_does_not_free_a_seat_for_a_patient_when_the_day_is_full(): void
    {
        $this->session->forceFill(['max_patients' => 7])->save();
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[5])->assertOk();

        // A staff booking is warned, not refused (Spec §9, §18.4): the day is
        // full even though a place stands empty.
        $this->addVisit('full', 9)->assertStatus(409)
            ->assertJsonPath('errors.code', 'OVER_CAPACITY_CONFIRMATION_REQUIRED');
    }

    // ------------------------------------------------------------ the queue payload

    public function test_the_released_patient_is_the_current_one_and_is_listed_last_without_a_key(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $payload = $this->queue();
        $items = $payload['items'];

        $this->assertSame($queue[5]->id, $payload['current_patient']['id']);
        $this->assertSame($queue[5]->id, end($items)['id']);
        $this->assertNull(end($items)['internal_queue_number']);

        $keys = array_filter(array_column($items, 'internal_queue_number'), fn ($key) => $key !== null);
        $this->assertSame($keys, array_values(array_unique($keys)), 'No two appointments report one position.');
        $this->assertSame($keys, collect($keys)->sort()->values()->all(), 'The rest stay in key order.');
    }

    // -------------------------------------------------------------------- afterwards

    public function test_finishing_the_consultation_admits_the_earliest_waiting_patient_not_the_released_row(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $this->patchJson("/api/v1/staff/visits/{$queue[5]->id}/status", ['status' => 'completed'])->assertOk();

        $this->assertSame('in_progress', $queue[3]->fresh()->status, 'p3 is next by key');
        $this->assertSame('completed', $queue[5]->fresh()->status);
        $this->assertNull($queue[5]->fresh()->queue_number, 'A finished consultation keeps no number either.');
    }

    public function test_the_floor_stays_after_a_quick_consultation_so_no_time_moves_earlier(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();
        $shown = $this->shownTimes();

        // Done after two minutes — well before the 15 it was assumed to take.
        Carbon::setTestNow($this->at('09:22'));
        $this->patchJson("/api/v1/staff/visits/{$queue[5]->id}/status", ['status' => 'completed'])->assertOk();

        $after = $this->shownTimes();

        // p3 is admitted at once, so compare the ones still waiting.
        foreach ([4, 7, 8] as $position) {
            $this->assertGreaterThanOrEqual(
                $shown[$queue[$position]->id],
                $after[$queue[$position]->id],
                "p{$position} was shown an earlier time after a quick consultation",
            );
        }
    }

    public function test_an_overrunning_out_of_turn_consultation_keeps_pushing_the_queue_and_the_live_tick_reports_it(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        // 09:36: the consultation has outlasted the 15 minutes assumed for it,
        // so the room is held until "now" — the first tick only records the state.
        Carbon::setTestNow($this->at('09:36'));
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);
        $this->assertSame('09:36', $this->shownTimes()[$queue[3]->id]);

        // 09:50: still in the room; nobody completed or changed anything, yet
        // everyone behind has moved — and the periodic tick is what tells the
        // connected screens.
        Carbon::setTestNow($this->at('09:50'));
        Event::fake([SessionQueueRecalculated::class]);
        $this->artisan('sessions:broadcast-live-delay-ticks')->assertExitCode(0);

        $this->assertSame('09:50', $this->shownTimes()[$queue[3]->id]);
        Event::assertDispatched(
            SessionQueueRecalculated::class,
            fn (SessionQueueRecalculated $event) => in_array($queue[3]->id, array_column($event->changes, 'visit_id'), true),
        );
    }

    public function test_the_patient_in_the_room_can_be_marked_as_not_attending(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $this->patchJson("/api/v1/staff/visits/{$queue[5]->id}/status", ['status' => 'no_show'])
            ->assertOk()
            ->assertJsonPath('data.visit.queue_number', null);
    }

    public function test_the_patient_in_the_room_can_still_be_postponed_and_is_booked_again_with_a_new_number(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $this->postJson("/api/v1/staff/sessions/{$this->session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $queue[5]->id,
            'target_time' => '11:30',
            'confirm' => true,
        ])->assertOk()->assertJsonPath('data.affected_count', 1);

        $source = $queue[5]->fresh();
        $this->assertSame('cancelled', $source->status);
        $this->assertNull($source->queue_number);

        $moved = Visit::query()
            ->where('session_visit_id', $this->session->id)
            ->where('clinic_patient_id', $source->clinic_patient_id)
            ->where('status', 'booked')
            ->firstOrFail();

        $this->assertNotNull($moved->queue_number, 'A postponed patient always receives a new number.');
        $this->assertNotSame(5000, $moved->sort_key);
        $this->assertNull($moved->place_released_at, 'The new appointment holds its own place.');
    }

    public function test_a_patient_who_gave_up_their_place_cannot_be_sent_back_to_wait(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();

        $this->patchJson("/api/v1/staff/visits/{$queue[5]->id}/status", ['status' => 'deferred'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION')
            ->assertJsonPath('errors.details.reason', 'place_released');

        $this->assertSame('in_progress', $queue[5]->fresh()->status);
    }

    public function test_a_patient_examined_in_turn_without_a_number_can_still_be_sent_back_to_wait(): void
    {
        $insertion = $this->visitAt(3, 'booked', ['sort_key' => 3500, 'queue_number' => null]);
        $this->visitAt(4);
        $this->examine($insertion)->assertOk();

        $this->patchJson("/api/v1/staff/visits/{$insertion->id}/status", ['status' => 'deferred'])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'deferred');
    }

    public function test_the_gap_insertion_cap_still_counts_a_released_insertion(): void
    {
        // Two insertions already in the gap after position 3; the third is the
        // one examined out of turn and releases its place.
        $this->visitAt(3);
        $this->visitAt(3, 'booked', ['sort_key' => 3250, 'queue_number' => null]);
        $this->visitAt(3, 'booked', ['sort_key' => 3500, 'queue_number' => null]);
        $third = $this->visitAt(3, 'booked', ['sort_key' => 3750, 'queue_number' => null]);
        $this->visitAt(4);

        $this->examine($third)->assertOk();

        $placement = app(SessionPlacementBuilder::class)
            ->forSession($this->session->fresh());

        $this->assertContains(3750, $placement->claimedKeys, 'Every key ever issued in the gap still counts (Spec §8.5).');
        $this->assertNotContains(3750, $placement->liveClaimedKeys, 'But the place itself is free to take.');
    }

    // ------------------------------------------------------------------- safety

    public function test_a_finished_appointment_is_refused_as_exactly_that(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->examine($queue[1])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION');

        $this->assertNull($queue[1]->fresh()->place_released_at);
    }

    public function test_a_second_press_on_the_same_patient_is_refused_and_changes_nothing(): void
    {
        $queue = $this->seedReferenceQueue();
        $this->examine($queue[5])->assertOk();
        $startedAt = $queue[5]->fresh()->started_at;
        $releasedAt = $queue[5]->fresh()->place_released_at;

        $this->examine($queue[5])->assertStatus(409)->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION');

        $this->assertEquals($startedAt, $queue[5]->fresh()->started_at);
        $this->assertEquals($releasedAt, $queue[5]->fresh()->place_released_at);
    }

    public function test_another_clinics_staff_cannot_examine_or_release_a_place(): void
    {
        $queue = $this->seedReferenceQueue();
        $other = ClinicStaff::factory()->create([
            'clinic_id' => Clinic::factory()->create(['timezone' => self::TIMEZONE])->id,
            'status' => 'active',
        ]);
        $this->authenticateAs($other);

        $this->examine($queue[5], ['confirm_session_activation' => true, 'confirm_end_current' => true])
            ->assertForbidden();

        $this->assertSame('booked', $queue[5]->fresh()->status);
        $this->assertNull($queue[5]->fresh()->place_released_at);
        $this->assertSame(5, $queue[5]->fresh()->queue_number);
    }

    public function test_an_unauthenticated_request_is_refused(): void
    {
        $queue = $this->seedReferenceQueue();

        $this->withHeader('Authorization', '')
            ->postJson("/api/v1/staff/visits/{$queue[5]->id}/examine-now")
            ->assertUnauthorized();
    }

    public function test_the_release_marker_cannot_be_set_through_the_request_body(): void
    {
        $queue = $this->seedReferenceQueue();

        // In turn, so nothing is released by the rules — and a body that asks
        // for it anyway must be ignored.
        $this->examine($queue[3], ['place_released_at' => '2026-01-01 00:00:00', 'queue_number' => 99])
            ->assertOk();

        $this->assertNull($queue[3]->fresh()->place_released_at);
        $this->assertSame(3, $queue[3]->fresh()->queue_number);
    }

    public function test_a_released_insertion_is_not_offered_to_a_booking_that_may_not_take_an_unnumbered_place(): void
    {
        // A released insertion has no number, so a patient (who is never given
        // an unnumbered place) must not be placed on it.
        $this->visitAt(3);
        $insertion = $this->visitAt(3, 'booked', ['sort_key' => 3500, 'queue_number' => null]);
        $this->visitAt(4);
        $this->examine($insertion)->assertOk();

        $placement = app(SessionPlacementBuilder::class)
            ->forSession($this->session->fresh());

        $result = app(PositionClaimService::class)->claim(
            $placement,
            CarbonImmutable::now(),
            mayReuseVacatedInsertion: false,
        );

        $this->assertNotSame(3500, $result->sortKey);
    }

    public function test_the_session_it_belongs_to_is_unchanged_by_an_in_session_examination(): void
    {
        $queue = $this->seedReferenceQueue();
        $before = SessionVisit::query()->findOrFail($this->session->id);

        $this->examine($queue[5])->assertOk();

        $after = $this->session->fresh();
        $this->assertSame($before->status, $after->status);
        $this->assertEquals($before->actual_started_at, $after->actual_started_at);
        $this->assertSame($before->accumulated_delay_seconds, $after->accumulated_delay_seconds);
    }
}

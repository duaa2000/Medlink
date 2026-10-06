<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Enums\VisitDeletionScope;
use App\Events\SessionQueueRecalculated;
use App\Exceptions\Deletion\DeletionRefusedException;
use App\Models\AdjustmentAffectedVisit;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Services\Deletion\VisitDeletionService;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Scheduling\SessionPlacementBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class VisitDeletionTest extends TestCase
{
    use BuildsNotifications;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
    }

    private function service(): VisitDeletionService
    {
        return app(VisitDeletionService::class);
    }

    /**
     * @param  'open'|'paused'|'completed'|'cancelled'  $status
     */
    private function sessionWith(string $status): SessionVisit
    {
        return SessionVisit::factory()->create(['status' => $status]);
    }

    private function visitIn(SessionVisit $session, string $state = 'booked'): Visit
    {
        $factory = Visit::factory()->forSession($session);

        return match ($state) {
            'in_progress' => $factory->inProgress()->create(),
            'completed' => $factory->completed()->create(),
            'cancelled' => $factory->cancelled()->create(),
            'no_show' => $factory->noShow()->create(),
            default => $factory->create(),
        };
    }

    // ------------------------------------------------------------ finished sessions

    public function test_every_appointment_of_a_finished_session_can_be_deleted(): void
    {
        foreach (['completed', 'cancelled'] as $sessionStatus) {
            $session = $this->sessionWith($sessionStatus);

            foreach (['completed', 'cancelled', 'no_show'] as $state) {
                $visit = $this->visitIn($session, $state);

                $result = $this->service()->deleteMany([$visit->id], VisitDeletionScope::FinishedSessionsOnly, DeletionMode::Soft, $this->admin);

                $this->assertSame(1, $result->deleted, "{$state} in a {$sessionStatus} session");
                $this->assertSoftDeleted($visit);
            }
        }
    }

    public function test_the_finished_only_scope_never_touches_a_live_session(): void
    {
        foreach (['open', 'paused'] as $sessionStatus) {
            $session = $this->sessionWith($sessionStatus);
            $visit = $this->visitIn($session);

            try {
                $this->service()->deleteMany([$visit->id], VisitDeletionScope::FinishedSessionsOnly, DeletionMode::Soft, $this->admin);
                $this->fail('A live appointment must be refused under the finished-only scope.');
            } catch (DeletionRefusedException $refusal) {
                $this->assertStringContainsString('their session is still open', $refusal->getMessage());
            }

            $this->assertNotSoftDeleted($visit);
        }
    }

    public function test_a_mixed_bulk_deletes_exactly_the_finished_ones_and_reports_what_it_kept(): void
    {
        $finished = $this->sessionWith('completed');
        $live = $this->sessionWith('open');
        $gone = [$this->visitIn($finished, 'completed'), $this->visitIn($finished, 'no_show')];
        $kept = [$this->visitIn($live), $this->visitIn($live), $this->visitIn($live, 'in_progress')];

        $result = $this->service()->deleteMany(
            [...array_map(fn (Visit $v) => $v->id, $gone), ...array_map(fn (Visit $v) => $v->id, $kept)],
            VisitDeletionScope::FinishedSessionsOnly,
            DeletionMode::Soft,
            $this->admin,
        );

        $this->assertSame(2, $result->deleted);
        $this->assertSame(0, $result->deletedInLiveSessions);
        $this->assertSame(2, $result->keptBecauseSessionIsOpen);
        $this->assertSame(1, $result->keptBecausePatientIsInTheRoom);
        $this->assertSame('Deleted 2 appointments. Kept 2: their session is still open. Kept 1: the patient is in the room.', $result->summary());

        foreach ($gone as $visit) {
            $this->assertSoftDeleted($visit);
        }
        foreach ($kept as $visit) {
            $this->assertNotSoftDeleted($visit);
        }
    }

    // ------------------------------------------------------------ live sessions (v14)

    public function test_the_all_scope_deletes_a_live_appointment_and_changes_nothing_for_the_others(): void
    {
        $session = $this->sessionWith('open');
        $first = $this->visitIn($session);
        $middle = $this->visitIn($session);
        $last = $this->visitIn($session);
        $last->forceFill(['is_over_capacity' => true])->save();
        $snapshot = fn (Visit $v): array => $v->fresh()->only(['queue_number', 'sort_key', 'is_over_capacity', 'requested_slot_time', 'status']);
        $before = [$snapshot($first), $snapshot($last)];

        $result = $this->service()->deleteMany([$middle->id], VisitDeletionScope::All, DeletionMode::Soft, $this->admin);

        $this->assertSame(1, $result->deletedInLiveSessions);
        $this->assertSoftDeleted($middle);
        $this->assertSame($before, [$snapshot($first), $snapshot($last)]);
    }

    public function test_a_deleted_live_position_and_number_can_be_taken_by_the_next_booking(): void
    {
        $session = $this->sessionWith('open');
        $this->visitIn($session);
        $second = $this->visitIn($session);
        $position = ['queue_number' => $second->queue_number, 'sort_key' => $second->sort_key];

        $this->service()->deleteMany([$second->id], VisitDeletionScope::All, DeletionMode::Soft, $this->admin);

        $taker = Visit::factory()->forSession($session)->create($position);

        $this->assertSame($position, $taker->only(['queue_number', 'sort_key']));
    }

    public function test_deleting_a_live_gap_insertion_lets_those_behind_it_recompute_earlier_and_announces_it_once(): void
    {
        Event::fake([SessionQueueRecalculated::class]);

        $session = $this->sessionWith('open');
        $first = $this->visitIn($session);
        $insertion = Visit::factory()->forSession($session)->create(['queue_number' => null, 'sort_key' => $first->sort_key + 500]);
        $behind = Visit::factory()->forSession($session)->create(['queue_number' => 2, 'sort_key' => $first->sort_key + 1000]);

        $notifier = app(RealtimeNotifier::class);
        $beforeTimes = $notifier->snapshotExpectedTimes($session->id);

        $this->service()->deleteMany([$insertion->id], VisitDeletionScope::All, DeletionMode::Soft, $this->admin);

        $afterTimes = $notifier->snapshotExpectedTimes($session->id);

        $this->assertLessThan(
            strtotime($beforeTimes[$behind->id]['expected_time']),
            strtotime($afterTimes[$behind->id]['expected_time']),
            'The appointment behind a removed insertion is recomputed earlier.',
        );
        $this->assertSame($beforeTimes[$first->id]['expected_time'], $afterTimes[$first->id]['expected_time']);

        Event::assertDispatchedTimes(SessionQueueRecalculated::class, 1);
        Event::assertDispatched(
            SessionQueueRecalculated::class,
            fn (SessionQueueRecalculated $event): bool => collect($event->changes)->pluck('visit_id')->all() === [$behind->id],
        );
    }

    public function test_nothing_is_announced_when_the_session_is_finished(): void
    {
        Event::fake([SessionQueueRecalculated::class]);
        $visit = $this->visitIn($this->sessionWith('completed'), 'completed');

        $this->service()->deleteMany([$visit->id], VisitDeletionScope::All, DeletionMode::Soft, $this->admin);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }

    public function test_the_patient_in_the_room_is_never_deleted(): void
    {
        $session = $this->sessionWith('open');
        $inRoom = $this->visitIn($session, 'in_progress');

        try {
            $this->service()->delete($inRoom, DeletionMode::Permanent, $this->admin);
            $this->fail('An appointment in the room must be refused.');
        } catch (DeletionRefusedException $refusal) {
            $this->assertSame('Nothing was deleted. Kept 1: the patient is in the room.', $refusal->getMessage());
        }

        $this->assertNotSoftDeleted($inRoom);
        $this->assertDatabaseHas('visits', ['id' => $inRoom->id]);
    }

    public function test_the_gap_cap_counts_only_the_keys_that_still_exist(): void
    {
        $session = $this->sessionWith('open');
        $first = $this->visitIn($session);
        $this->visitIn($session);
        $keys = [$first->sort_key + 100, $first->sort_key + 200, $first->sort_key + 300];
        $insertions = array_map(
            fn (int $key): Visit => Visit::factory()->forSession($session)->create(['queue_number' => null, 'sort_key' => $key]),
            $keys,
        );

        $builder = app(SessionPlacementBuilder::class);
        $inTheGap = fn (): array => array_values(array_filter(
            $builder->forSession($session->fresh())->claimedKeys,
            fn (int $key): bool => $key > $first->sort_key && $key < $first->sort_key + 1000,
        ));

        $this->assertEqualsCanonicalizing($keys, $inTheGap());

        $this->service()->delete($insertions[1], DeletionMode::Soft, $this->admin);

        // The cap (Spec §8.5) is counted from these keys, so the gap has room again.
        $this->assertEqualsCanonicalizing([$keys[0], $keys[2]], $inTheGap());
    }

    // ------------------------------------------------------------ permanent mode and records

    public function test_a_permanent_deletion_erases_the_row_its_postponement_records_and_the_ledger_reference(): void
    {
        $session = $this->sessionWith('completed');
        $visit = $this->visitIn($session, 'completed');
        $adjustment = SessionAdjustment::factory()->forSession($session)->create();
        $affected = AdjustmentAffectedVisit::query()->create(['session_adjustment_id' => $adjustment->id, 'visit_id' => $visit->id]);
        $notification = $this->notification($session->clinic, visit: $visit);

        $this->service()->deleteMany([$visit->id], VisitDeletionScope::FinishedSessionsOnly, DeletionMode::Permanent, $this->admin);

        $this->assertDatabaseMissing('visits', ['id' => $visit->id]);
        $this->assertDatabaseMissing('adjustment_affected_visits', ['id' => $affected->id]);
        $this->assertNull($notification->fresh()->visit_id);
        $this->assertNotNull($adjustment->fresh());
    }

    public function test_a_recoverable_deletion_trashes_the_postponement_records_and_leaves_the_ledger_alone(): void
    {
        $session = $this->sessionWith('completed');
        $visit = $this->visitIn($session, 'completed');
        $adjustment = SessionAdjustment::factory()->forSession($session)->create();
        $affected = AdjustmentAffectedVisit::query()->create(['session_adjustment_id' => $adjustment->id, 'visit_id' => $visit->id]);
        $notification = $this->notification($session->clinic, visit: $visit);

        $this->service()->delete($visit, DeletionMode::Soft, $this->admin);

        $this->assertSoftDeleted($affected);
        $this->assertSame($visit->id, $notification->fresh()->visit_id);
    }

    public function test_a_second_call_is_a_no_op_and_keeps_the_first_timestamp(): void
    {
        $visit = $this->visitIn($this->sessionWith('completed'), 'completed');

        $this->service()->delete($visit, DeletionMode::Soft, $this->admin);
        $stamp = Visit::withTrashed()->find($visit->id)->deleted_at;

        $this->travel(5)->minutes();
        $result = $this->service()->delete($visit, DeletionMode::Soft, $this->admin);

        $this->assertSame(0, $result->deleted);
        $this->assertTrue($stamp->equalTo(Visit::withTrashed()->find($visit->id)->deleted_at));
    }

    // ------------------------------------------------------------ limits and impact

    public function test_an_empty_or_oversized_selection_is_refused(): void
    {
        try {
            $this->service()->deleteMany([], VisitDeletionScope::All, DeletionMode::Soft, $this->admin);
            $this->fail('An empty selection must be refused.');
        } catch (DeletionRefusedException $refusal) {
            $this->assertSame('Select at least one appointment.', $refusal->getMessage());
        }

        $this->expectException(DeletionRefusedException::class);
        $this->service()->deleteMany(range(1, VisitDeletionService::MAX_BULK + 1), VisitDeletionScope::All, DeletionMode::Soft, $this->admin);
    }

    public function test_the_impact_splits_the_selection_by_what_will_happen_to_it(): void
    {
        $finished = $this->sessionWith('completed');
        $live = $this->sessionWith('open');
        $ids = [
            $this->visitIn($finished, 'completed')->id,
            $this->visitIn($live)->id,
            $this->visitIn($live)->id,
            $this->visitIn($live, 'in_progress')->id,
        ];

        $impact = $this->service()->impactOfMany($ids);

        $this->assertSame([
            'Appointments in finished sessions' => 1,
            'Appointments in live sessions' => 2,
            'Patients in the room (never deleted)' => 1,
        ], $impact->counts);
        $this->assertCount(1, $impact->warnings);
    }

    public function test_staff_and_patients_cannot_delete_appointments(): void
    {
        $visit = $this->visitIn($this->sessionWith('completed'), 'completed');
        $staff = ClinicStaff::factory()->create(['clinic_id' => $visit->clinic_id, 'doctor_id' => $visit->clinic->doctor_id]);
        $patient = Patient::factory()->create();

        $this->assertTrue(Gate::forUser($this->admin)->allows('delete', $visit));
        $this->assertTrue(Gate::forUser($this->admin)->allows('deleteAny', Visit::class));
        $this->assertFalse(Gate::forUser($staff)->allows('delete', $visit));
        $this->assertFalse(Gate::forUser($staff)->allows('deleteAny', Visit::class));
        $this->assertFalse(Gate::forUser($patient)->allows('delete', $visit));
    }
}

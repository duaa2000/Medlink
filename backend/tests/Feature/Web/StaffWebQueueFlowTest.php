<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The domain flows the secretary portal drives, exercised through the
 * session-authenticated mount rather than the token one.
 *
 * The point is not to re-test the domain — the API suites do that — but to
 * prove that re-mounting the same controllers under auth:staff_web changes
 * none of it: the same refusals, the same confirmation exchanges, the same
 * idempotency behaviour.
 */
class StaffWebQueueFlowTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): ClinicStaff
    {
        return ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);
    }

    private function timezone(ClinicStaff $staff): string
    {
        return $staff->clinic->timezone ?: config('app.timezone');
    }

    private function sessionFor(ClinicStaff $staff, int $maxPatients = 20): SessionVisit
    {
        return SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($this->timezone($staff))->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => $maxPatients,
        ]);
    }

    /**
     * Created one at a time, not with `count()`.
     *
     * VisitFactory derives `queue_number` and `sort_key` by querying the rows
     * already in the session, and a batched `count()` resolves every row's
     * attributes before any of them is saved — so all three would claim
     * number 1 and collide on UNIQUE(session_visit_id, queue_number,
     * is_active).
     *
     * @return list<Visit>
     */
    private function visitsIn(SessionVisit $session, int $count): array
    {
        $visits = [];

        for ($i = 0; $i < $count; $i++) {
            $visits[] = Visit::factory()->forSession($session)->create();
        }

        return $visits;
    }

    private function freezeClinicTimeAt(ClinicStaff $staff, string $time): void
    {
        $timezone = $this->timezone($staff);

        Carbon::setTestNow(Carbon::parse(
            Carbon::today($timezone)->toDateString().' '.$time,
            $timezone,
        ));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_queue_is_readable_through_the_session_mount(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->visitsIn($session, 3);

        $this->actingAs($staff, 'staff_web')
            ->getJson('/staff/api/sessions/'.$session->id.'/visits')
            ->assertOk()
            ->assertJsonPath('data.ordering', 'internal_queue_number_asc')
            ->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.counts.total', 3);
    }

    public function test_a_session_cannot_be_started_before_its_planned_start(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '08:30:00');

        $this->actingAs($staff, 'staff_web')
            ->postJson('/staff/api/sessions/'.$session->id.'/start')
            ->assertStatus(422);

        $this->assertNull(
            $session->fresh()->actual_started_at,
            'A refused start must leave the session untouched.'
        );
    }

    public function test_a_session_starts_once_its_planned_start_has_passed(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $this->freezeClinicTimeAt($staff, '09:05:00');

        $this->actingAs($staff, 'staff_web')
            ->postJson('/staff/api/sessions/'.$session->id.'/start')
            ->assertOk()
            ->assertJsonPath('data.is_started', true);

        $this->assertNotNull($session->fresh()->actual_started_at);
    }

    /**
     * STAFF_API_DOCS.md §7.9: over capacity is warned, then confirmed. The
     * first request must create nothing at all.
     */
    public function test_an_over_capacity_booking_is_warned_before_it_is_accepted(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff, maxPatients: 1);
        Visit::factory()->forSession($session)->create();

        $before = Visit::query()->count();

        $this->actingAs($staff, 'staff_web')
            ->withHeader('Idempotency-Key', 'over-capacity-1')
            ->postJson('/staff/api/sessions/'.$session->id.'/visits', [
                'phone' => '0955000111',
                'attendee_name' => 'مريض زائر',
            ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'OVER_CAPACITY_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.capacity.max_patients', 1);

        $this->assertSame(
            $before,
            Visit::query()->count(),
            'A booking refused pending confirmation must leave no trace.'
        );

        $this->actingAs($staff, 'staff_web')
            ->withHeader('Idempotency-Key', 'over-capacity-1')
            ->postJson('/staff/api/sessions/'.$session->id.'/visits', [
                'phone' => '0955000111',
                'attendee_name' => 'مريض زائر',
                'confirm_over_capacity' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_over_capacity', true);

        $this->assertSame($before + 1, Visit::query()->count());
    }

    /**
     * The browser reuses one key for a booking attempt and its retries. A
     * retry after a timeout must return the original appointment, not a second
     * one for the same patient.
     */
    public function test_an_idempotent_retry_returns_the_original_booking(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);

        $payload = ['phone' => '0955000222', 'attendee_name' => 'سلمى نجار'];

        $first = $this->actingAs($staff, 'staff_web')
            ->withHeader('Idempotency-Key', 'walk-in-retry')
            ->postJson('/staff/api/sessions/'.$session->id.'/visits', $payload)
            ->assertCreated();

        $second = $this->actingAs($staff, 'staff_web')
            ->withHeader('Idempotency-Key', 'walk-in-retry')
            ->postJson('/staff/api/sessions/'.$session->id.'/visits', $payload)
            ->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Visit::query()->count());
    }

    public function test_a_staff_cancellation_needs_no_reason(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $visit = Visit::factory()->forSession($session)->create();

        $this->actingAs($staff, 'staff_web')
            ->postJson('/staff/api/visits/'.$visit->id.'/cancel', [])
            ->assertOk()
            ->assertJsonPath('data.cancellation_reason', null);

        $fresh = $visit->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertNull($fresh->cancellation_reason);
    }

    public function test_a_staff_cancellation_keeps_a_reason_when_one_is_given(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $visit = Visit::factory()->forSession($session)->create();

        $this->actingAs($staff, 'staff_web')
            ->postJson('/staff/api/visits/'.$visit->id.'/cancel', [
                'cancellation_reason' => 'اتصل المريض واعتذر',
            ])
            ->assertOk();

        $fresh = $visit->fresh();
        $this->assertSame('cancelled', $fresh->status);
        $this->assertSame('اتصل المريض واعتذر', $fresh->cancellation_reason);
    }

    public function test_a_staff_cancellation_without_a_reason_still_refuses_another_clinics_appointment(): void
    {
        $foreign = Visit::factory()->forSession($this->sessionFor($this->staff()))->create();

        $this->actingAs($this->staff(), 'staff_web')
            ->postJson('/staff/api/visits/'.$foreign->id.'/cancel', [])
            ->assertForbidden();

        $this->assertSame('booked', $foreign->fresh()->status);
    }

    public function test_a_staff_cancellation_without_a_reason_still_refuses_a_guest(): void
    {
        $visit = Visit::factory()->forSession($this->sessionFor($this->staff()))->create();

        $this->postJson('/staff/api/visits/'.$visit->id.'/cancel', [])->assertUnauthorized();

        $this->assertSame('booked', $visit->fresh()->status);
    }

    /**
     * Scheduling Spec §8.3.2, §11: a cancelled appointment gives its number up
     * to the place — which keeps its time, so nobody behind it advances — and
     * nobody else is renumbered. The portal renders queue_number exactly as
     * given, which only works if this holds.
     */
    public function test_a_cancellation_renumbers_nobody_else(): void
    {
        $staff = $this->staff();
        $session = $this->sessionFor($staff);
        $visits = $this->visitsIn($session, 3);

        $before = array_map(fn (Visit $visit) => [$visit->id, $visit->queue_number], $visits);

        $this->actingAs($staff, 'staff_web')
            ->postJson('/staff/api/visits/'.$visits[1]->id.'/cancel', [
                'cancellation_reason' => 'إلغاء',
            ])
            ->assertOk();

        foreach ($before as [$id, $queueNumber]) {
            $expected = $id === $visits[1]->id ? null : $queueNumber;

            $this->assertSame(
                $expected,
                Visit::query()->whereKey($id)->value('queue_number'),
                'Cancelling one appointment releases its own number and renumbers nobody else.'
            );
        }
    }
}

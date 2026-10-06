<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Events\VisitChanged;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Scheduling Spec §11a and §21.12 — postponement.
 *
 * Both halves are covered: moving an appointment later within its own day, and
 * moving it to another day. They share one mechanism — the appointment is
 * cancelled in place, keeping its internal key, and a second row takes the new
 * position — so the tests that matter most are the ones asserting that nobody
 * else moved: a postponement that pulls the queue forward would satisfy every
 * other assertion here while breaking §11a.4 and §12.6.
 */
class PostponementTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create(['role' => 'secretary', 'status' => 'active']);

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'postponement-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    /**
     * A source and a target session in one clinic, the target strictly later.
     *
     * @return array{ClinicStaff, SessionVisit, SessionVisit}
     */
    private function twoDays(int $maxPatients = 60): array
    {
        $staff = $this->actingAsStaff();

        $source = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(3)->toDateString())
            ->withCapacity($maxPatients)
            ->create();

        $target = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(10)->toDateString())
            ->withCapacity($maxPatients)
            ->create(['clinic_id' => $staff->clinic_id, 'start_time' => $source->start_time]);

        return [$staff, $source, $target];
    }

    /** A session on a given date with an explicit capacity and consultation duration, for the vacated-slot-reuse and gap-insertion tests below where both figures matter. */
    private function sessionOn(ClinicStaff $staff, string $date, int $maxPatients = 60, int $duration = 15): SessionVisit
    {
        return SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->onDate($date)
            ->withCapacity($maxPatients)
            ->create(['consultation_duration_minutes' => $duration]);
    }

    private function expectedTimeOf(Visit $visit): ?string
    {
        $resolver = new ExpectedTimeResolver(
            app(ExpectedTimeCalculator::class),
            app(SessionSchedule::class),
        );

        return $resolver->forVisit($visit->fresh(['sessionVisit.clinic']))?->toIso8601String();
    }

    // ------------------------------------------------- confirmation (§11a.4)

    public function test_an_unconfirmed_postponement_changes_nothing_and_previews_the_outcome(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();

        $response = $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
        ])->assertStatus(409);

        $response->assertJsonPath('errors.code', 'POSTPONE_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.postponement.affected_count', 1)
            ->assertJsonPath('errors.details.postponement.visits.0.source_visit_id', $visit->id)
            ->assertJsonPath('errors.details.postponement.visits.0.session_visit_id', $target->id);

        // The preview is produced by really doing the work and rolling it back,
        // so the strongest thing to assert is that nothing survived.
        $this->assertSame('booked', $visit->fresh()->status);
        $this->assertSame(0, Visit::query()->where('session_visit_id', $target->id)->count());
        $this->assertSame(0, SessionAdjustment::query()->count());
    }

    public function test_a_confirmed_postponement_cancels_the_source_and_rebooks_in_the_target(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();
        $originalNumber = $visit->queue_number;

        $response = $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $response->assertJsonPath('data.affected_count', 1)
            ->assertJsonPath('data.affected.0.source_visit_id', $visit->id)
            ->assertJsonPath('data.affected.0.source_status', 'cancelled')
            ->assertJsonPath('data.affected.0.session_visit_id', $target->id);

        $this->assertSame('cancelled', $visit->fresh()->status);

        // §11a.1: the number in the target is the target's own, not carried across.
        $created = Visit::query()->where('session_visit_id', $target->id)->sole();
        $this->assertNotSame($visit->id, $created->id);
        $this->assertSame('booked', $created->status);
        $this->assertNotNull($created->queue_number);

        // The source is a record now: its number went back to its place (§8.3.2).
        $this->assertNotNull($originalNumber);
        $this->assertNull($visit->fresh()->queue_number);
    }

    /**
     * §11a.1 — the source keeps its internal key so its slot stays occupied.
     * This is the mechanism, not a side effect: it is what stops the queue
     * behind it advancing.
     */
    public function test_the_cancelled_source_keeps_its_internal_key(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();
        $key = $visit->sort_key;

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $this->assertSame((int) $key, (int) $visit->fresh()->sort_key);
    }

    // -------------------------------------------- the never-earlier invariant

    /**
     * Spec §11a.4 and §13 — "a group shifted later leaves a gap, and that gap
     * pulls nobody forward". Folded into the postponement suite because it is
     * the invariant most easily broken by a future change to this feature.
     */
    public function test_nobody_left_behind_is_pulled_forward(): void
    {
        [, $source, $target] = $this->twoDays();

        $first = Visit::factory()->forSession($source)->create();
        $second = Visit::factory()->forSession($source)->create();
        $third = Visit::factory()->forSession($source)->create();

        $before = [
            $second->id => $this->expectedTimeOf($second),
            $third->id => $this->expectedTimeOf($third),
        ];

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $first->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $this->assertSame($before[$second->id], $this->expectedTimeOf($second->fresh()));
        $this->assertSame($before[$third->id], $this->expectedTimeOf($third->fresh()));
    }

    public function test_no_other_patient_is_renumbered_or_re_keyed(): void
    {
        [, $source, $target] = $this->twoDays();

        $moved = Visit::factory()->forSession($source)->create();
        $stayed = Visit::factory()->forSession($source)->create();

        $number = $stayed->queue_number;
        $key = $stayed->sort_key;

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $moved->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $this->assertSame((int) $number, (int) $stayed->fresh()->queue_number);
        $this->assertSame((int) $key, (int) $stayed->fresh()->sort_key);
    }

    // -------------------------------------------------- rejections (§11a.3)

    public function test_a_target_earlier_than_the_source_is_refused(): void
    {
        $staff = $this->actingAsStaff();

        $source = SessionVisit::factory()->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(10)->toDateString())->create();
        $earlier = SessionVisit::factory()->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(3)->toDateString())
            ->create(['clinic_id' => $staff->clinic_id, 'start_time' => $source->start_time]);

        $visit = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $earlier->id,
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'POSTPONE_WOULD_MOVE_EARLIER');

        $this->assertSame('booked', $visit->fresh()->status);
    }

    public function test_a_cancelled_source_session_is_refused(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();
        $source->update(['status' => 'cancelled']);

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE')
            ->assertJsonPath('errors.details.attempted_action', 'postpone');
    }

    public function test_a_completed_appointment_cannot_be_postponed(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->completed()->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'VISIT_ALREADY_FINISHED');
    }

    public function test_a_no_show_appointment_cannot_be_postponed(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->noShow()->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'VISIT_ALREADY_FINISHED');
    }

    // ------------------------------------------------------- group (§11a.2b)

    public function test_a_group_moves_every_appointment_in_the_range(): void
    {
        [, $source, $target] = $this->twoDays();

        $a = Visit::factory()->forSession($source)->create();
        $b = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'group',
            'from_time' => substr((string) $source->start_time, 0, 5),
            'target_session_id' => $target->id,
            'confirm' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.affected_count', 2);

        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertSame(2, Visit::query()->where('session_visit_id', $target->id)->count());
    }

    public function test_a_group_is_recorded_as_postpone_day_and_a_single_as_postpone_selected(): void
    {
        [, $source, $target] = $this->twoDays();
        Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'group',
            'from_time' => substr((string) $source->start_time, 0, 5),
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $adjustment = SessionAdjustment::query()->sole();

        $this->assertSame('postpone_day', $adjustment->action);
        $this->assertSame((int) $source->id, (int) $adjustment->session_visit_id);
    }

    /**
     * Spec §20.4 — `adjustment_affected_visits` was created for this feature
     * and until now nothing had ever written it.
     */
    public function test_where_each_appointment_went_is_recorded(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $created = Visit::query()->where('session_visit_id', $target->id)->sole();

        $this->assertDatabaseHas('adjustment_affected_visits', [
            'visit_id' => $visit->id,
            'new_session_visit_id' => $target->id,
            'new_queue_number' => $created->queue_number,
        ]);
    }

    /** §19 — when and what, never who. */
    public function test_no_actor_is_recorded(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $columns = array_keys(SessionAdjustment::query()->sole()->getAttributes());

        foreach ($columns as $column) {
            $this->assertStringNotContainsString('staff', $column);
            $this->assertStringNotContainsString('by_', $column);
        }
    }

    // ------------------------------------------------------- authorization

    public function test_another_clinics_source_session_is_forbidden(): void
    {
        $this->actingAsStaff();
        $foreign = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($foreign)->create();

        $this->postJson("/api/v1/staff/sessions/{$foreign->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $foreign->id,
            'confirm' => true,
        ])->assertForbidden();
    }

    /**
     * The target arrives in the request body, so nothing has authorized it. A
     * valid id from another clinic must not become a cross-tenant write.
     */
    public function test_another_clinics_target_session_is_refused(): void
    {
        [, $source] = $this->twoDays();
        $foreignTarget = SessionVisit::factory()
            ->onDate(Carbon::today()->addDays(20)->toDateString())
            ->create();

        $visit = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $foreignTarget->id,
            'confirm' => true,
        ])->assertNotFound();

        $this->assertSame('booked', $visit->fresh()->status);
        $this->assertSame(0, Visit::query()->where('session_visit_id', $foreignTarget->id)->count());
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $session = SessionVisit::factory()->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", ['mode' => 'single'])
            ->assertUnauthorized();
    }

    // --------------------------------------------------------- validation

    public function test_placement_and_numbering_fields_are_rejected_outright(): void
    {
        [, $source, $target] = $this->twoDays();
        $visit = Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
            'queue_number' => 1,
            'sort_key' => 1000,
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'VALIDATION_FAILED');
    }

    public function test_a_group_may_not_send_a_shift_when_moving_to_another_day(): void
    {
        [, $source, $target] = $this->twoDays();
        Visit::factory()->forSession($source)->create();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'group',
            'from_time' => '09:00',
            'target_session_id' => $target->id,
            'shift_minutes' => 30,
            'confirm' => true,
        ])->assertStatus(422);
    }

    // ---------------------------------------------- same day (§11a.1, v6.2)

    /**
     * A source session on a future date with four appointments, so the
     * arithmetic is stated once. Planned start and duration come from the
     * template; ranks are 1..4 and the keys are 1000..4000.
     *
     * @return array{ClinicStaff, SessionVisit, list<Visit>}
     */
    private function oneDayWithFour(): array
    {
        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(3)->toDateString())
            ->withCapacity(60)
            ->create();

        $visits = [];

        for ($i = 0; $i < 4; $i++) {
            $visits[] = Visit::factory()->forSession($session)->create();
        }

        return [$staff, $session, $visits];
    }

    private function lastSlotTimeOf(SessionVisit $session): string
    {
        // Far enough into the session to land past every claimed position.
        return CarbonImmutable::parse(substr((string) $session->session_date, 0, 10).' '.$session->start_time)
            ->addMinutes(($session->consultationDurationMinutes() ?: 15) * 6)
            ->format('H:i');
    }

    public function test_a_same_day_postponement_moves_the_patient_later(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();
        $first = $visits[0];
        $publishedAt = $this->expectedTimeOf($first);

        $response = $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $first->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        $response->assertJsonPath('data.affected_count', 1)
            ->assertJsonPath('data.affected.0.source_visit_id', $first->id)
            ->assertJsonPath('data.affected.0.session_visit_id', (int) $session->id);

        $created = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'booked')
            ->orderByDesc('sort_key')
            ->first();

        $this->assertNotSame((int) $first->id, (int) $created->id);
        $this->assertGreaterThan((int) $first->sort_key, (int) $created->sort_key);
        $this->assertTrue($this->expectedTimeOf($created) > $publishedAt);
    }

    /**
     * The heart of the design. The vacated row stays in the ordering, so the
     * three appointments behind it keep the exact times they were published
     * (§11a.4, §13). If this fails, postponement is pulling patients forward.
     */
    public function test_a_same_day_postponement_pulls_nobody_forward(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();

        $before = [];

        foreach ([1, 2, 3] as $i) {
            $before[$visits[$i]->id] = $this->expectedTimeOf($visits[$i]);
        }

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visits[0]->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        foreach ([1, 2, 3] as $i) {
            $this->assertSame(
                $before[$visits[$i]->id],
                $this->expectedTimeOf($visits[$i]->fresh()),
                'A patient behind the postponed one moved.'
            );
        }
    }

    /** The vacated row's key is what holds the place — the number goes back to the place. */
    public function test_the_vacated_row_keeps_its_key_and_gives_up_its_number(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();
        $first = $visits[0];
        $key = (int) $first->sort_key;
        $number = $first->queue_number;

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $first->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        $vacated = $first->fresh();

        $this->assertSame('cancelled', $vacated->status);
        $this->assertSame('postponed', $vacated->cancellation_reason);
        $this->assertSame($key, (int) $vacated->sort_key);
        $this->assertNotNull($number);
        $this->assertNull($vacated->queue_number);
    }

    /** Spec §11a.1 as amended in v6.2 — one rule, both cases. */
    public function test_a_same_day_postponement_issues_a_new_number(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();
        $first = $visits[0];

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $first->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        $created = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'booked')
            ->orderByDesc('sort_key')
            ->first();

        $this->assertNotNull($created->queue_number);
        $this->assertNotSame($first->queue_number, $created->queue_number);
        $this->assertNull($first->fresh()->queue_number, 'The vacated row gave its number back to its place.');
    }

    /**
     * A same-day move is the same appointment in the same session, so its
     * channel and its capacity snapshot are carried across rather than
     * recomputed. Recomputing the channel would reclassify an Advance patient
     * as Daily for no reason but being postponed (§18.3, invariant 3).
     */
    public function test_a_same_day_postponement_preserves_channel_and_capacity_snapshot(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();
        $first = $visits[0];
        $first->update(['booking_channel' => 'advance', 'is_over_capacity' => true]);

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $first->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        $created = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'booked')
            ->orderByDesc('sort_key')
            ->first();

        $this->assertSame('advance', $created->booking_channel);
        $this->assertTrue((bool) $created->is_over_capacity);
    }

    public function test_no_other_patient_is_renumbered_by_a_same_day_postponement(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();

        $numbers = [];
        $keys = [];

        foreach ([1, 2, 3] as $i) {
            $numbers[$visits[$i]->id] = $visits[$i]->queue_number;
            $keys[$visits[$i]->id] = (int) $visits[$i]->sort_key;
        }

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visits[0]->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        foreach ([1, 2, 3] as $i) {
            $fresh = $visits[$i]->fresh();
            $this->assertSame($numbers[$visits[$i]->id], $fresh->queue_number);
            $this->assertSame($keys[$visits[$i]->id], (int) $fresh->sort_key);
        }
    }

    public function test_an_unconfirmed_same_day_postponement_changes_nothing(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visits[0]->id,
            'target_time' => $this->lastSlotTimeOf($session),
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'POSTPONE_CONFIRMATION_REQUIRED')
            ->assertJsonPath('errors.details.postponement.same_day', true);

        $this->assertSame('booked', $visits[0]->fresh()->status);
        $this->assertSame(4, Visit::query()->where('session_visit_id', $session->id)->count());
        $this->assertSame(0, SessionAdjustment::query()->count());
    }

    /** §11a.3 rejection 1 — a target earlier than the published time. */
    public function test_a_same_day_target_earlier_than_the_published_time_is_refused(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();
        $last = $visits[3];

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $last->id,
            'target_time' => substr((string) $session->start_time, 0, 5),
            'confirm' => true,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'POSTPONE_WOULD_MOVE_EARLIER');

        $this->assertSame('booked', $last->fresh()->status);
    }

    public function test_a_same_day_single_move_requires_a_target_time(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visits[0]->id,
            'confirm' => true,
        ])->assertStatus(422);
    }

    /** §11a.2(a) — one offset applied to the whole range, order preserved. */
    public function test_a_same_day_group_shifts_the_range_later_in_order(): void
    {
        [, $session, $visits] = $this->oneDayWithFour();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'group',
            'from_time' => substr((string) $session->start_time, 0, 5),
            'shift_minutes' => 90,
            'confirm' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.affected_count', 4);

        foreach ($visits as $visit) {
            $this->assertSame('cancelled', $visit->fresh()->status);
        }

        $moved = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'booked')
            ->orderBy('sort_key')
            ->get();

        $this->assertCount(4, $moved);

        // Relative order preserved: the appointment that was first is still
        // first among the moved ones.
        $this->assertSame(
            $visits[0]->clinic_patient_id,
            $moved->first()->clinic_patient_id
        );
    }

    /**
     * A same-day move creates its appointment directly rather than through
     * BookingService, so it must announce it itself — otherwise a client
     * watching the stream sees a patient vanish and never reappear.
     */
    public function test_a_same_day_postponement_announces_both_appointments(): void
    {
        Event::fake([VisitChanged::class]);

        [, $session, $visits] = $this->oneDayWithFour();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visits[0]->id,
            'target_time' => $this->lastSlotTimeOf($session),
            'confirm' => true,
        ])->assertOk();

        Event::assertDispatched(
            VisitChanged::class,
            fn (VisitChanged $event) => $event->changeType === 'postponed'
                && (int) $event->visit->id === (int) $visits[0]->id
        );

        Event::assertDispatched(
            VisitChanged::class,
            fn (VisitChanged $event) => $event->changeType === 'booked'
                && (int) $event->visit->id !== (int) $visits[0]->id
        );
    }

    /**
     * The defect the v6.2 migration also fixes, kept as a regression test:
     * before it, `v_sv_cp_an_uq` counted cancelled rows, so this produced a
     * unique-constraint violation — a 500 — where the service had already
     * decided the booking was allowed.
     *
     * Also now exercises v7 §8.3 (proposed) — vacated-slot reuse for route
     * (c) — since a second no-time booking for the same attendee lands
     * exactly on the position the cancelled visit vacated. Fuller coverage of
     * that behavior lives in `tests/Feature/Booking/VacatedSlotReuseTest.php`.
     */
    public function test_a_cancelled_appointment_can_be_rebooked_in_the_same_session(): void
    {
        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->onDate(Carbon::today()->addDays(3)->toDateString())
            ->withCapacity(60)
            ->create();

        $patient = Patient::factory()->create();

        $first = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $session->id,
            patient: $patient,
            attendeeName: 'أحمد علي',
            bookedByStaff: $staff,
        ));

        $first->update(['status' => 'cancelled', 'cancellation_reason' => 'اعتذر المريض']);

        $second = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: (int) $session->id,
            patient: $patient,
            attendeeName: 'أحمد علي',
            bookedByStaff: $staff,
        ));

        $this->assertNotSame((int) $first->id, (int) $second->id);
        $this->assertSame('booked', $second->status);

        // v7 §8.3 (proposed, this session's own scheduling-v7 work): a
        // no-time route (c) booking now claims a position vacated by a
        // cancelled visit at that position's identical internal key, rather
        // than being routed past it — this is no longer "a different
        // position" as it was pre-v7. The vacated row's own key is untouched.
        $this->assertSame((int) $first->sort_key, (int) $second->sort_key);

        // The place's own number goes to its next occupant (§8.3.2): the
        // cancelled visit released it when it left.
        $this->assertSame(intdiv((int) $second->sort_key, 1000), (int) $second->queue_number);

        // The cancelled row stays as a record: same status and key, no number.
        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame((int) $first->sort_key, (int) $first->fresh()->sort_key);
        $this->assertNull($first->fresh()->queue_number);
    }

    // ------------------------------------ different-day, no time (v7 §8.3)

    /**
     * The staff-web postpone screen's different-day toggle, off by default,
     * omits target_time entirely — moveToAnotherDay() then calls
     * BookingService::create() with requestedTime: null, exactly like an
     * ordinary no-time booking (route (c), v7 §8.3). This confirms a single
     * postponed appointment gets the same vacated-slot-reuse behaviour that
     * tests/Feature/Booking/VacatedSlotReuseTest.php proves for an ordinary
     * booking — postponement does not have its own placement mechanism.
     */
    public function test_a_different_day_single_move_with_no_time_reuses_a_vacated_slot(): void
    {
        $staff = $this->actingAsStaff();

        $source = $this->sessionOn($staff, Carbon::today()->addDays(3)->toDateString());
        $target = $this->sessionOn($staff, Carbon::today()->addDays(10)->toDateString(), 3, 15);

        $visit = Visit::factory()->forSession($source)->create();

        $booked = [];
        foreach (range(1, 3) as $i) {
            $booked[] = app(BookingService::class)->create(new BookingRequest(
                sessionVisitId: (int) $target->id,
                patient: Patient::factory()->create(),
                attendeeName: "مريض {$i}",
                bookedByStaff: $staff,
            ));
        }

        // Vacate the middle position (sort_key 2000).
        $vacated = $booked[1];
        $vacated->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'confirm' => true,
        ])->assertOk();

        $created = Visit::query()
            ->where('session_visit_id', $target->id)
            ->where('status', 'booked')
            ->whereNotIn('id', [$booked[0]->id, $booked[2]->id])
            ->sole();

        // Identical-key reuse — the same position the cancelled visit
        // vacated, not a slot past the end of the map.
        $this->assertSame((int) $vacated->sort_key, (int) $created->sort_key);

        // The place's own number (§8.3.2) — the vacated visit released it.
        $this->assertSame(2, (int) $created->queue_number);

        $vacated->refresh();
        $this->assertNull($vacated->queue_number);
        $this->assertSame('cancelled', $vacated->status);
        $this->assertNotSame((int) $created->id, (int) $vacated->id);
    }

    /**
     * The same mechanism, exercised through a group of two — each moved
     * appointment independently finds its own vacated position via the
     * ordinary per-visit loop in PostponementService::postpone(), which was
     * unverified for this specific combination before this change. Two
     * distinct gaps are vacated so a bug that let both group members land on
     * the same slot (a collision the unique sort_key/session index would
     * otherwise mask as a 500 rather than a placement defect) is caught.
     */
    public function test_a_different_day_group_move_with_no_time_reuses_a_vacated_slot_per_visit(): void
    {
        $staff = $this->actingAsStaff();

        $source = $this->sessionOn($staff, Carbon::today()->addDays(3)->toDateString());
        $target = $this->sessionOn($staff, Carbon::today()->addDays(10)->toDateString(), 6, 15);

        $a = Visit::factory()->forSession($source)->create();
        $b = Visit::factory()->forSession($source)->create();

        $booked = [];
        foreach (range(1, 4) as $i) {
            $booked[] = app(BookingService::class)->create(new BookingRequest(
                sessionVisitId: (int) $target->id,
                patient: Patient::factory()->create(),
                attendeeName: "مريض {$i}",
                bookedByStaff: $staff,
            ));
        }

        // Vacate positions 2 and 4 (sort_key 2000, 4000) — two separate gaps.
        $booked[1]->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);
        $booked[3]->update(['status' => 'cancelled', 'cancellation_reason' => 'test']);

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'group',
            'from_time' => substr((string) $source->start_time, 0, 5),
            'target_session_id' => $target->id,
            'confirm' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.affected_count', 2);

        $this->assertSame('cancelled', $a->fresh()->status);
        $this->assertSame('cancelled', $b->fresh()->status);

        $newlyBooked = Visit::query()
            ->where('session_visit_id', $target->id)
            ->where('status', 'booked')
            ->whereNotIn('id', [$booked[0]->id, $booked[2]->id])
            ->get();

        $this->assertCount(2, $newlyBooked);

        $vacatedKeys = [(int) $booked[1]->sort_key, (int) $booked[3]->sort_key];
        $usedKeys = $newlyBooked->pluck('sort_key')->map(fn ($key) => (int) $key)->sort()->values()->all();
        sort($vacatedKeys);

        // Both vacated positions were used, each by a different appointment
        // — not the same one twice, and nothing appended past the map.
        $this->assertSame($vacatedKeys, $usedKeys);

        // Each takes its place's own number; the vacated visits hold none.
        $reusedNumbers = $newlyBooked->pluck('queue_number')->map(fn ($number) => (int) $number)->sort()->values()->all();
        $this->assertSame([2, 4], $reusedNumbers);
        $this->assertNull($booked[1]->fresh()->queue_number);
        $this->assertNull($booked[3]->fresh()->queue_number);
    }

    /**
     * A different-day move with an explicit target_time (the toggle switched
     * on) that happens to land on an already-claimed position must still
     * gap-insert, capped at 3 per gap — the same routing every other
     * placement uses (§8.3). Not a vacated position: the position is live.
     */
    public function test_a_different_day_directed_time_on_a_claimed_position_gap_inserts(): void
    {
        $staff = $this->actingAsStaff();

        $source = $this->sessionOn($staff, Carbon::today()->addDays(3)->toDateString());
        $target = $this->sessionOn($staff, Carbon::today()->addDays(10)->toDateString(), 60, 15);

        $visit = Visit::factory()->forSession($source)->create();

        $timezone = $staff->clinic->timezone ?: config('app.timezone');
        $targetDateOnly = substr((string) $target->session_date, 0, 10);

        foreach (['09:00', '09:15'] as $i => $time) {
            app(BookingService::class)->create(new BookingRequest(
                sessionVisitId: (int) $target->id,
                patient: Patient::factory()->create(),
                attendeeName: "مريض {$i}",
                bookedByStaff: $staff,
                requestedTime: CarbonImmutable::parse($targetDateOnly.' '.$time, $timezone),
            ));
        }

        $claimed = Visit::query()->where('session_visit_id', $target->id)->where('sort_key', 1000)->firstOrFail();

        $this->postJson("/api/v1/staff/sessions/{$source->id}/postpone", [
            'mode' => 'single',
            'visit_id' => $visit->id,
            'target_session_id' => $target->id,
            'target_time' => '09:00',
            'confirm' => true,
            // 09:00 falls inside the first appointment: the booking goes after
            // it, published later than typed (Spec §8.3, v10).
            'confirm_schedule_drift' => true,
        ])->assertOk();

        $inserted = Visit::query()
            ->where('session_visit_id', $target->id)
            ->orderByDesc('id')
            ->first();

        $this->assertNotSame((int) $claimed->sort_key, (int) $inserted->sort_key,
            'A directed time on a claimed position must gap-insert, not reuse the key.');
        $this->assertNull($inserted->queue_number, 'A gap insertion has no number at creation.');
    }
}

<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Enums\VisitStatus;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A session completes itself, and only when nothing is left to work.
 *
 * There is no manual completion. The rule is entirely derived from appointment
 * state, which removes the possibility of a staff member closing a day while a
 * patient is still waiting — including a `deferred` patient, who by Scheduling
 * Spec §10 is present in the waiting room expecting to be seen.
 *
 * The planned `end_time` plays no part (Spec §15): a session runs past it for as
 * long as its appointments need.
 */
class AutomaticSessionCompletionTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create(['status' => 'active']);

        $this->withHeader(
            'Authorization',
            'Bearer '.app(ApiTokenService::class)->issueFor($staff, 'auto', '127.0.0.1', ['*'])->accessToken
        );

        return $staff;
    }

    private function setStatus(Visit $visit, string $status): TestResponse
    {
        return $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => $status]);
    }

    // ------------------------------------------------ the state sets are explicit

    public function test_terminal_and_non_terminal_states_are_defined_and_disjoint(): void
    {
        $nonTerminal = VisitStatus::nonTerminal();
        $terminal = VisitStatus::terminal();

        $this->assertSame(['booked', 'called', 'in_progress', 'deferred'], $nonTerminal);
        $this->assertSame(['completed', 'no_show', 'cancelled'], $terminal);

        $this->assertSame([], array_intersect($nonTerminal, $terminal));

        // Every enum case belongs to exactly one set — a new status cannot be
        // added without deciding which it is.
        $all = array_map(fn (VisitStatus $c) => $c->value, VisitStatus::cases());
        sort($all);
        $union = [...$nonTerminal, ...$terminal];
        sort($union);
        $this->assertSame($all, $union);
    }

    public function test_deferred_is_non_terminal_because_the_patient_is_waiting(): void
    {
        $this->assertTrue(VisitStatus::Deferred->isNonTerminal());
        $this->assertFalse(VisitStatus::Deferred->isTerminal());
    }

    // -------------------------------------------------------- automatic completion

    public function test_completing_the_last_appointment_completes_the_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'completed');

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_session_stays_open_while_any_appointment_is_still_waiting(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        Visit::factory()->forSession($session)->create();   // still booked

        $this->setStatus($finished, 'completed')
            ->assertOk()
            ->assertJsonPath('data.session.status', 'open');

        $this->assertSame('open', $session->fresh()->status);
    }

    /**
     * Each non-terminal state must independently hold the session open.
     */
    public function test_no_single_non_terminal_appointment_permits_completion(): void
    {
        foreach (VisitStatus::nonTerminal() as $holdingStatus) {
            $staff = $this->actingAsStaff();
            $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

            $finished = Visit::factory()->forSession($session)->inProgress()->create();
            $holder = Visit::factory()->forSession($session)->create();

            // Put the second appointment into the state under test.
            $holder->forceFill(['status' => $holdingStatus])->save();

            $this->setStatus($finished, 'completed')->assertOk();

            $this->assertSame(
                'open',
                $session->fresh()->status,
                "A [{$holdingStatus}] appointment must keep the session open."
            );
        }
    }

    public function test_a_no_show_is_terminal_and_permits_completion(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        $absent = Visit::factory()->forSession($session)->create();

        $this->setStatus($absent, 'no_show')->assertOk();
        $this->assertSame('open', $session->fresh()->status);

        $this->setStatus($finished, 'completed')->assertOk();
        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_cancelling_the_last_outstanding_appointment_completes_the_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", [
            'cancellation_reason' => 'المريض اعتذر عن الحضور',
        ])
            ->assertOk()
            ->assertJsonPath('data.session.status', 'completed');

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_paused_session_still_completes_when_its_work_is_done(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->paused()->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_an_empty_session_is_never_completed(): void
    {
        // Nothing to finish, so "no appointments remaining" must not be read as
        // "the day is over" — otherwise every unbooked future session would close.
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->assertFalse(app(SessionLifecycleService::class)->completeIfFinished($session));
        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_completion_does_not_wait_for_the_planned_end_time(): void
    {
        // Spec §15: the planned end is a reference, never a deadline — in either
        // direction. A session whose work is done completes immediately, long
        // before its scheduled end.
        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $session->forceFill([
            'session_date' => Carbon::today()->toDateString(),
            'end_time' => '23:59:00',
        ])->save();

        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_session_past_its_planned_end_is_not_auto_completed_while_work_remains(): void
    {
        $staff = $this->actingAsStaff();

        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $session->forceFill([
            'session_date' => Carbon::today()->toDateString(),
            'end_time' => '00:01:00',
        ])->save();

        $finished = Visit::factory()->forSession($session)->inProgress()->create();
        Visit::factory()->forSession($session)->create();

        $this->setStatus($finished, 'completed')->assertOk();

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_completion_is_idempotent_and_never_reopens_a_session(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->setStatus($visit, 'completed')->assertOk();
        $this->assertSame('completed', $session->fresh()->status);

        $lifecycle = app(SessionLifecycleService::class);

        // A second evaluation is a no-op, not a second write.
        $this->assertFalse($lifecycle->completeIfFinished($session->fresh()));
        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_cancelled_session_is_not_reclassified_as_completed(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->cancelled()->create();
        Visit::factory()->forSession($session)->cancelled()->create();

        $this->assertFalse(app(SessionLifecycleService::class)->completeIfFinished($session));
        $this->assertSame('cancelled', $session->fresh()->status);
    }

    public function test_automatic_completion_renumbers_nobody(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $first = Visit::factory()->forSession($session)->completed()->create();
        $second = Visit::factory()->forSession($session)->inProgress()->create();

        $numbers = [$first->queue_number, $second->queue_number];

        $this->setStatus($second, 'completed')->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
        $this->assertSame($numbers[0], $first->fresh()->queue_number);
        $this->assertSame($numbers[1], $second->fresh()->queue_number);
    }

    public function test_completion_only_ever_considers_its_own_session(): void
    {
        $staff = $this->actingAsStaff();

        // Distinct dates: UNIQUE(clinic_id, session_date, start_time) forbids two
        // sessions at the same clinic, date and time.
        $finishing = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $other = SessionVisit::factory()->forClinic($staff->clinic)
            ->onDate(Carbon::parse($finishing->session_date)->addWeek()->toDateString())
            ->create();

        $visit = Visit::factory()->forSession($finishing)->inProgress()->create();
        Visit::factory()->forSession($other)->create();

        $this->setStatus($visit, 'completed')->assertOk();

        $this->assertSame('completed', $finishing->fresh()->status);
        $this->assertSame('open', $other->fresh()->status);
    }

    public function test_the_final_appointment_keeps_its_recorded_outcome(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $response = $this->setStatus($visit, 'completed')->assertOk();

        $response->assertJsonPath('data.visit.status', 'completed')
            ->assertJsonPath('data.session.status', 'completed');

        $fresh = $visit->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertNotNull($fresh->ended_at);
    }
}

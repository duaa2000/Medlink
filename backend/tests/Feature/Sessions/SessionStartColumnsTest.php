<?php

namespace Tests\Feature\Sessions;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Services\Sessions\SessionProvisioner;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Scheduling Spec §7.6, §12.1, §12.3, §12.3a — the session-start and delay
 * columns, and the invariants the schema itself is expected to enforce.
 *
 * No behaviour is wired up yet: nothing sets `actual_started_at`, and the delay
 * accumulator does not exist. These tests fix the shape those services will
 * write into, and guard the forbidden columns of §20.2.
 */
class SessionStartColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_session_has_not_started_and_carries_no_delay(): void
    {
        $session = SessionVisit::factory()->create();

        $this->assertNull(
            $session->actual_started_at,
            'A session must start un-started. Spec §7.6: reaching the planned start starts nothing.'
        );
        $this->assertSame(0, $session->accumulated_delay_seconds);
    }

    public function test_actual_started_at_is_cast_to_a_datetime(): void
    {
        $session = SessionVisit::factory()->create();

        $session->actual_started_at = '2026-08-25 09:07:12';
        $session->save();

        $this->assertInstanceOf(Carbon::class, $session->fresh()->actual_started_at);
    }

    /**
     * §12.3: `Δ` is monotonically non-decreasing and starts at zero, so a
     * negative value is not a state the domain has. The column is unsigned so
     * the database refuses it rather than relying on every future caller to
     * remember.
     */
    public function test_the_delay_column_refuses_a_negative_value(): void
    {
        $session = SessionVisit::factory()->create();

        $this->expectException(QueryException::class);

        $session->accumulated_delay_seconds = -1;
        $session->save();
    }

    /**
     * §7.6 and §20.2 F3: session start records *when*, never *who*. The absence
     * is a decision, so it is asserted rather than left to inspection.
     */
    public function test_no_actor_column_exists_for_session_start(): void
    {
        $this->assertFalse(
            Schema::hasColumn('session_visits', 'started_by_staff_id'),
            'Spec §20.2 F3 forbids started_by_staff_id: no audit trail is kept for starting a session.'
        );
    }

    /**
     * §20.2 F1 and F4. `over_capacity_count` is derived live from
     * `max(0, active − max_patients)` and must never be stored; there is no
     * Advance-to-Daily release step, so no state records one.
     */
    public function test_forbidden_session_columns_are_absent(): void
    {
        foreach (['over_capacity_count', 'daily_window_released_at'] as $column) {
            $this->assertFalse(
                Schema::hasColumn('session_visits', $column),
                "Spec §20.2 forbids session_visits.{$column}."
            );
        }
    }

    /**
     * §12.1: `D` is the one Expected Time input that could otherwise shrink and
     * pull published times earlier, so it is frozen when the session is
     * materialized rather than read live from the clinic.
     */
    public function test_provisioning_snapshots_the_clinics_consultation_duration(): void
    {
        $clinic = Clinic::factory()->create(['standard_appointment_duration_minutes' => 20]);
        $template = ScheduleTemplate::factory()->for($clinic)->create();
        $date = $this->nextDateFor($template->day_of_week);

        $session = app(SessionProvisioner::class)->ensureSessionFor($clinic, $template, $date);

        $this->assertSame(20, $session->consultation_duration_minutes);

        $clinic->update(['standard_appointment_duration_minutes' => 5]);

        $this->assertSame(
            20,
            $session->fresh()->consultation_duration_minutes,
            'Changing the clinic setting must not reach a session that already exists (Spec §12.1).'
        );
    }

    /**
     * Total capacity is mandatory, and the same default applies at every layer
     * that can create a row. An omitted value must never leave a session
     * without a placement map (Scheduling Spec 6.3.2).
     */
    public function test_a_session_created_without_a_capacity_takes_the_default(): void
    {
        $session = new SessionVisit;

        $this->assertSame(60, $session->max_patients);
    }

    public function test_the_database_refuses_a_session_with_no_capacity(): void
    {
        $session = SessionVisit::factory()->create();

        $this->expectException(QueryException::class);

        SessionVisit::query()->whereKey($session->id)->update(['max_patients' => null]);
    }

    private function nextDateFor(string $dayOfWeek): Carbon
    {
        $weekday = app(SessionProvisioner::class)->weekdayFor($dayOfWeek);
        $date = Carbon::today();

        while ($date->dayOfWeek !== $weekday) {
            $date = $date->addDay();
        }

        return $date;
    }
}

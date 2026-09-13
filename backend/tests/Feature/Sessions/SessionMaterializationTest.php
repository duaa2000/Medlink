<?php

namespace Tests\Feature\Sessions;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * On-demand materialization of a templated day.
 *
 * A `SessionVisit` is generated from a schedule template the first time someone
 * needs the concrete day (Booking Policy §8). Nothing pre-generates a calendar,
 * so before this both actors hit the same wall: the patient was handed
 * `session_visit_id: null` by availability and could not book it, and staff got
 * a 404 for a perfectly ordinary working day.
 *
 * The natural key is `(clinic_id, session_date, start_time)`, matching the
 * `sv_csac_uq` unique index, so two callers racing for the same slot converge on
 * one row rather than creating two.
 */
class SessionMaterializationTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Damascus';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function clinic(array $attributes = []): Clinic
    {
        return Clinic::factory()->create([
            'timezone' => self::TZ,
            'advance_booking_window_days' => 7,
            'standard_appointment_duration_minutes' => 15,
            ...$attributes,
        ]);
    }

    private function actingAsPatient(): Patient
    {
        Auth::forgetGuards();

        $patient = Patient::factory()->create();

        $this->withHeader(
            'Authorization',
            'Bearer '.app(ApiTokenService::class)->issueFor($patient, 'mat', '127.0.0.1', ['*'])->accessToken
        );

        return $patient;
    }

    private function actingAsStaffOf(Clinic $clinic): ClinicStaff
    {
        Auth::forgetGuards();

        $staff = ClinicStaff::factory()->create([
            'clinic_id' => $clinic->id,
            'role' => 'secretary',
            'status' => 'active',
        ]);

        $this->withHeader(
            'Authorization',
            'Bearer '.app(ApiTokenService::class)->issueFor($staff, 'mat', '127.0.0.1', ['*'])->accessToken
        );

        return $staff;
    }

    /**
     * Freeze the clock and return a future date the template can be built for,
     * so "materialized on demand" is never confused with "already existed".
     */
    private function freezeAndTakeNextWeek(string $clinicLocal = '2026-08-24 08:00:00'): Carbon
    {
        Carbon::setTestNow(Carbon::parse($clinicLocal, self::TZ));

        return Carbon::parse($clinicLocal, self::TZ)->addWeek()->startOfDay();
    }

    private function templateFor(Clinic $clinic, Carbon $date, string $start = '09:00:00', string $end = '13:00:00'): ScheduleTemplate
    {
        return ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($date->englishDayOfWeek))
            ->between($start, $end)
            ->withCapacity(20, 12)
            ->create();
    }

    // ------------------------------------------------------- patient — §7.4

    public function test_a_templated_date_with_no_row_is_materialized_and_returns_a_real_id(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $this->assertSame(0, SessionVisit::query()->count());

        $session = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0');

        $this->assertIsInt($session['session_visit_id']);
        $this->assertSame(1, SessionVisit::query()->count());

        $row = SessionVisit::query()->sole();
        $this->assertSame($clinic->id, $row->clinic_id);
        $this->assertSame($date->toDateString(), substr((string) $row->session_date, 0, 10));
        $this->assertSame('open', $row->status);
    }

    /**
     * Spec §12.1 and §6.3.2: capacity, quota and `D` are snapshotted at
     * materialization so a later settings change cannot reach a day that is
     * already running or already booked.
     */
    public function test_materialization_snapshots_capacity_quota_and_duration(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic(['standard_appointment_duration_minutes' => 20]);
        $template = $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")->assertOk();

        $row = SessionVisit::query()->sole();
        $this->assertSame($template->max_patients, $row->max_patients);
        $this->assertSame($template->advance_booking_quota, $row->advance_booking_quota);
        $this->assertSame(20, $row->consultation_duration_minutes);
        $this->assertSame($template->id, $row->schedule_template_id);
    }

    public function test_asking_twice_returns_the_same_id_and_creates_no_second_row(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $url = "/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}";

        $first = $this->getJson($url)->assertOk()->json('data.sessions.0.session_visit_id');
        $second = $this->getJson($url)->assertOk()->json('data.sessions.0.session_visit_id');

        $this->assertSame($first, $second);
        $this->assertSame(1, SessionVisit::query()->count());
    }

    public function test_an_unscheduled_date_returns_no_sessions_and_creates_nothing(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();

        // Templated for the day *after* the one asked about.
        $this->templateFor($clinic, $date->copy()->addDay());
        $this->actingAsPatient();

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")
            ->assertOk()
            ->assertJsonPath('data.sessions', []);

        $this->assertSame(0, SessionVisit::query()->count());
    }

    /**
     * §7.3 is deliberately left virtual — it scans up to 180 days to find the
     * nearest bookable ones, and materializing there would create a row for
     * every templated day in the horizon just because someone browsed.
     */
    public function test_the_availability_window_still_lists_the_day_without_materializing_it(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        $this->assertNotEmpty($days);
        $this->assertNull($days[0]['sessions'][0]['session_visit_id']);
        $this->assertSame(0, SessionVisit::query()->count());
    }

    /**
     * The whole point of the change: list days, open one, book it.
     */
    public function test_a_patient_can_book_the_id_that_the_single_date_endpoint_materialized(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic(['daily_booking_enabled' => false]);
        $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $sessionId = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.session_visit_id');

        $response = $this->withHeader('Idempotency-Key', 'mat-book-1')
            ->postJson('/api/v1/patient/visits', ['session_visit_id' => $sessionId])
            ->assertCreated();

        // Phase 9 intact: both are real values, not placeholders.
        $this->assertNotNull($response->json('data.queue_number'));
        $this->assertNotNull($response->json('data.expected_time'));

        // The number is 2, not 1. This session is C=20, Q=12, whose placement
        // map labels position 1 Daily and position 2 Advance, and §8.4 route (c)
        // claims the first free position *carrying a label the channel may
        // take*. Number 1 belongs to whoever books it same-day.
        //
        // It asserted 1 before the map's labels were consulted at all, when
        // every booking simply packed from position 1 — the clustering §6.3.2
        // exists to prevent. Advance capacity is unchanged either way: it is
        // bounded by Q, so the same 12 bookings fit, in 12 different places.
        $this->assertSame(2, $response->json('data.queue_number'));
    }

    // --------------------------------------------------------- staff — by-date

    public function test_by_date_materializes_a_templated_day_instead_of_returning_404(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $template = $this->templateFor($clinic, $date);
        $this->actingAsStaffOf($clinic);

        $data = $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")
            ->assertOk()
            ->json('data');

        $this->assertIsInt($data['id']);
        $this->assertSame($template->max_patients, $data['capacity']['max_patients']);
        $this->assertSame(1, SessionVisit::query()->count());
    }

    public function test_by_date_twice_returns_the_same_session(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);
        $this->actingAsStaffOf($clinic);

        $url = "/api/v1/staff/sessions/by-date/{$date->toDateString()}";

        $this->assertSame(
            $this->getJson($url)->assertOk()->json('data.id'),
            $this->getJson($url)->assertOk()->json('data.id'),
        );
        $this->assertSame(1, SessionVisit::query()->count());
    }

    public function test_an_unscheduled_weekday_is_still_a_404(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date->copy()->addDay());
        $this->actingAsStaffOf($clinic);

        $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")->assertNotFound();

        $this->assertSame(0, SessionVisit::query()->count());
    }

    /**
     * A past templated day that never ran is not invented retroactively —
     * materialization is for days still to come.
     */
    public function test_a_past_templated_day_with_no_row_is_not_fabricated(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-24 08:00:00', self::TZ));
        $past = Carbon::parse('2026-08-17', self::TZ);

        $clinic = $this->clinic();
        $this->templateFor($clinic, $past);
        $this->actingAsStaffOf($clinic);

        $this->getJson("/api/v1/staff/sessions/by-date/{$past->toDateString()}")->assertNotFound();

        $this->assertSame(0, SessionVisit::query()->count());
    }

    /**
     * Both sittings are created, not only the earliest: `by-date` answers with
     * the earliest, so nothing else would ever reach the evening one.
     */
    public function test_every_sitting_on_the_date_is_materialized_and_the_earliest_is_returned(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date, '14:00:00', '18:00:00');
        $this->templateFor($clinic, $date, '09:00:00', '13:00:00');
        $this->actingAsStaffOf($clinic);

        $data = $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")
            ->assertOk()
            ->json('data');

        $this->assertSame('09:00', $data['start_time']);
        $this->assertSame(2, SessionVisit::query()->count());

        // The later sitting is reachable by id, as §7.1 says it must be.
        $evening = SessionVisit::query()->where('start_time', '14:00:00')->sole();
        $this->getJson("/api/v1/staff/sessions/{$evening->id}")->assertOk();
    }

    public function test_staff_can_add_a_walk_in_to_a_session_by_date_materialized(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);
        $this->actingAsStaffOf($clinic);

        $sessionId = $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")
            ->assertOk()
            ->json('data.id');

        $this->withHeader('Idempotency-Key', 'mat-walkin-1')
            ->postJson("/api/v1/staff/sessions/{$sessionId}/visits", [
                'phone' => '+963991234567',
                'attendee_name' => 'سامر خليل',
            ])
            ->assertCreated();
    }

    // ------------------------------------------------------------ cross-cutting

    /**
     * Spec §6.3.2: once materialized, the session's capacity is its own. A
     * template edit describes future days, never one already generated.
     */
    public function test_editing_the_template_afterwards_does_not_change_the_snapshot(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $template = $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $url = "/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}";
        $this->getJson($url)->assertOk();

        $template->update(['max_patients' => 99, 'advance_booking_quota' => 60]);

        $this->assertSame(20, SessionVisit::query()->sole()->max_patients);
        $this->assertSame(
            20,
            $this->getJson($url)->assertOk()->json('data.sessions.0.max_patients'),
        );
    }

    /**
     * Materialization is always scoped to the clinic in the request, so no actor
     * can cause a row to appear in a clinic they did not ask about.
     */
    public function test_staff_cannot_materialize_another_clinics_day(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $theirs = $this->clinic();
        $this->templateFor($theirs, $date);

        $ours = $this->clinic();
        $this->actingAsStaffOf($ours);

        // Our own clinic has no template for that weekday, so there is nothing
        // to open — and the other clinic's templated day stays unmaterialized.
        $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")->assertNotFound();

        $this->assertSame(0, SessionVisit::query()->count());
    }

    public function test_a_patient_only_materializes_the_clinic_they_asked_about(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $asked = $this->clinic();
        $other = $this->clinic();
        $this->templateFor($asked, $date);
        $this->templateFor($other, $date);
        $this->actingAsPatient();

        $this->getJson("/api/v1/patient/clinics/{$asked->id}/availability/{$date->toDateString()}")->assertOk();

        $this->assertSame(1, SessionVisit::query()->count());
        $this->assertSame($asked->id, SessionVisit::query()->sole()->clinic_id);
    }

    /**
     * Materialization resolves through templates, but the *answer* must not.
     * A session whose template was later edited or deleted has no template
     * covering its weekday any more — and it may hold a day's bookings, so
     * resolving by template alone would make a real working day unreachable.
     */
    public function test_an_existing_session_is_returned_even_with_no_template_for_that_weekday(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $template = $this->templateFor($clinic, $date);

        $session = SessionVisit::factory()->fromTemplate($template)
            ->onDate($date->toDateString())->create();

        // The clinic stops running that weekday. The generated day survives.
        $template->delete();

        $this->actingAsStaffOf($clinic);

        $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")
            ->assertOk()
            ->assertJsonPath('data.id', $session->id);
    }

    /**
     * Authorization runs before materialization, not after. A GET that writes
     * must not write for a caller who was going to be refused anyway.
     */
    public function test_a_refused_request_materializes_nothing(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic(['status' => 'inactive']);
        $this->templateFor($clinic, $date);
        $this->actingAsPatient();

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")
            ->assertForbidden();

        $this->assertSame(0, SessionVisit::query()->count());
    }

    /**
     * The natural key, exercised directly: two callers converging on one slot
     * must not produce two rows. Sequential rather than genuinely parallel —
     * PHPUnit has no threads — so this pins the lock-and-return path; the
     * `sv_csac_uq` unique index is the backstop if two requests race past it.
     */
    public function test_the_patient_and_staff_paths_converge_on_one_row(): void
    {
        $date = $this->freezeAndTakeNextWeek();
        $clinic = $this->clinic();
        $this->templateFor($clinic, $date);

        $this->actingAsPatient();
        $patientSaw = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$date->toDateString()}")
            ->assertOk()
            ->json('data.sessions.0.session_visit_id');

        $this->actingAsStaffOf($clinic);
        $staffSaw = $this->getJson("/api/v1/staff/sessions/by-date/{$date->toDateString()}")
            ->assertOk()
            ->json('data.id');

        $this->assertSame($patientSaw, $staffSaw);
        $this->assertSame(1, SessionVisit::query()->count());
    }
}

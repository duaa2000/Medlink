<?php

namespace Tests\Feature\Api\V1\Staff;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class StaffEndpointsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Sanctum's RequestGuard memoises the resolved user and a test shares one
     * application instance across requests, so switching principals mid-test
     * would otherwise keep authenticating as the first one — and an assertion
     * about the second principal would silently be about the first. Each real
     * HTTP request starts with clean guard state; this restores it.
     */
    private function actingAsStaff(?ClinicStaff $staff = null, string $role = 'secretary'): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create(['role' => $role, 'status' => 'active']);

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'staff-endpoint-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    /**
     * A session whose doctor has been confirmed as present. "Examine now" is
     * only accepted in a running session (or after a confirmation that starts
     * it, which the dedicated activation tests cover), so every test about the
     * examination itself starts from one.
     */
    private function startedSession(ClinicStaff $staff): SessionVisit
    {
        return SessionVisit::factory()
            ->forClinic($staff->clinic)
            ->create(['actual_started_at' => now()->subHour()]);
    }

    // ---------------------------------------------------------------- profile

    public function test_staff_profile_returns_clinic_context_and_never_the_password(): void
    {
        $staff = $this->actingAsStaff();

        $response = $this->getJson('/api/v1/staff/me')->assertOk();

        $response->assertJsonPath('data.id', $staff->id)
            ->assertJsonPath('data.clinic.clinic_id', $staff->clinic_id);

        $this->assertStringNotContainsString('password', $response->getContent());
    }

    // --------------------------------------------------------------- settings

    public function test_both_roles_can_read_and_update_clinic_settings(): void
    {
        foreach (['doctor', 'secretary'] as $role) {
            $staff = $this->actingAsStaff(role: $role);

            $this->getJson("/api/v1/staff/clinics/{$staff->clinic_id}/settings")
                ->assertOk()
                ->assertJsonPath('data.clinic_id', $staff->clinic_id);

            $this->patchJson("/api/v1/staff/clinics/{$staff->clinic_id}/settings", [
                'standard_appointment_duration_minutes' => 20,
            ])
                ->assertOk()
                ->assertJsonPath('data.standard_appointment_duration_minutes', 20);
        }
    }

    public function test_settings_expose_the_full_booking_configuration(): void
    {
        $staff = $this->actingAsStaff();

        $data = $this->getJson("/api/v1/staff/clinics/{$staff->clinic_id}/settings")->json('data');

        foreach ([
            'standard_appointment_duration_minutes',
            'advance_booking_window_days',
            'daily_booking_enabled',
            'daily_booking_opens_minutes_before',
            'daily_booking_closes_minutes_before',
            'allow_patient_time_selection',
            'show_phone_to_patients',
            'contact_phone',
            'status',
        ] as $field) {
            $this->assertArrayHasKey($field, $data, "[{$field}] should be visible to staff.");
        }
    }

    public function test_another_clinics_settings_are_forbidden_on_read_and_write(): void
    {
        $other = Clinic::factory()->create();
        $this->actingAsStaff();

        $this->getJson("/api/v1/staff/clinics/{$other->id}/settings")->assertForbidden();

        $this->patchJson("/api/v1/staff/clinics/{$other->id}/settings", [
            'standard_appointment_duration_minutes' => 30,
        ])->assertForbidden();

        $this->assertSame(15, $other->fresh()->standard_appointment_duration_minutes);
    }

    public function test_administrative_settings_are_rejected(): void
    {
        $staff = $this->actingAsStaff();
        $uri = "/api/v1/staff/clinics/{$staff->clinic_id}/settings";

        foreach (['doctor_id' => 1, 'governorate_id' => 1, 'status' => 'inactive', 'clinic_id' => 1] as $field => $value) {
            $this->patchJson($uri, [$field => $value])
                ->assertStatus(422)
                ->assertJsonPath('errors.code', 'VALIDATION_FAILED');
        }

        // Subscription state is untouched: staff cannot deactivate their clinic.
        $this->assertSame('active', $staff->clinic->fresh()->status);
    }

    public function test_settings_bounds_are_enforced(): void
    {
        $staff = $this->actingAsStaff();
        $uri = "/api/v1/staff/clinics/{$staff->clinic_id}/settings";

        $this->patchJson($uri, ['advance_booking_window_days' => 181])->assertStatus(422);
        $this->patchJson($uri, ['standard_appointment_duration_minutes' => 4])->assertStatus(422);

        // Both offsets count backwards from the session start, so closing must
        // not sit further back than opening.
        $this->patchJson($uri, [
            'daily_booking_opens_minutes_before' => 30,
            'daily_booking_closes_minutes_before' => 90,
        ])->assertStatus(422);

        // Scheduling Spec §7.1 permits opening on the previous day.
        $this->patchJson($uri, [
            'daily_booking_opens_minutes_before' => 1500,
            'daily_booking_closes_minutes_before' => 30,
        ])->assertOk();
    }

    // ------------------------------------------------------- schedule templates

    public function test_both_roles_can_manage_schedule_templates(): void
    {
        foreach (['doctor', 'secretary'] as $role) {
            $this->actingAsStaff(role: $role);

            $created = $this->postJson('/api/v1/staff/schedule-templates', [
                'day_of_week' => 'sunday',
                'start_time' => '09:00',
                'end_time' => '13:00',
                'max_patients' => 20,
                'advance_booking_quota' => 12,
            ])->assertCreated()->json('data');

            $this->patchJson('/api/v1/staff/schedule-templates/'.$created['id'], ['max_patients' => 25])
                ->assertOk()
                ->assertJsonPath('data.max_patients', 25);

            $this->deleteJson('/api/v1/staff/schedule-templates/'.$created['id'])->assertOk();
        }
    }

    public function test_advance_quota_cannot_exceed_capacity(): void
    {
        $this->actingAsStaff();

        $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'sunday',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'max_patients' => 10,
            'advance_booking_quota' => 11,
        ])->assertStatus(422);
    }

    public function test_overlapping_templates_on_the_same_day_are_rejected(): void
    {
        $staff = $this->actingAsStaff();

        ScheduleTemplate::factory()->forClinic($staff->clinic)
            ->onDay('sunday')->between('09:00:00', '13:00:00')->create();

        $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'sunday',
            'start_time' => '12:00',
            'end_time' => '15:00',
        ])->assertStatus(422);

        // Adjacent is not overlapping.
        $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'sunday',
            'start_time' => '13:00',
            'end_time' => '15:00',
        ])->assertCreated();
    }

    public function test_end_time_must_follow_start_time_and_clinic_id_is_rejected(): void
    {
        $this->actingAsStaff();

        $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'sunday',
            'start_time' => '13:00',
            'end_time' => '09:00',
        ])->assertStatus(422);

        $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'sunday',
            'start_time' => '09:00',
            'end_time' => '13:00',
            'clinic_id' => 999,
        ])->assertStatus(422);
    }

    public function test_a_created_template_always_belongs_to_the_callers_clinic(): void
    {
        $staff = $this->actingAsStaff();

        $id = $this->postJson('/api/v1/staff/schedule-templates', [
            'day_of_week' => 'monday',
            'start_time' => '09:00',
            'end_time' => '13:00',
        ])->assertCreated()->json('data.id');

        $this->assertSame($staff->clinic_id, ScheduleTemplate::find($id)->clinic_id);
    }

    public function test_another_clinics_template_cannot_be_touched(): void
    {
        $foreign = ScheduleTemplate::factory()->create();
        $this->actingAsStaff();

        $this->patchJson('/api/v1/staff/schedule-templates/'.$foreign->id, ['max_patients' => 5])
            ->assertForbidden();

        $this->deleteJson('/api/v1/staff/schedule-templates/'.$foreign->id)->assertForbidden();
    }

    // --------------------------------------------------------------- sessions

    public function test_a_session_can_be_fetched_by_date_for_the_callers_clinic(): void
    {
        $staff = $this->actingAsStaff();
        $template = ScheduleTemplate::factory()->forClinic($staff->clinic)->create();

        $today = Carbon::now($staff->clinic->timezone)->startOfDay();

        $mine = SessionVisit::factory()->fromTemplate($template)
            ->onDate($today->toDateString())->create();

        SessionVisit::factory()->create(); // another clinic, same date range

        $this->getJson('/api/v1/staff/sessions/by-date/'.$today->toDateString())
            ->assertOk()
            ->assertJsonPath('data.id', $mine->id)
            ->assertJsonPath('data.session_date', $today->toDateString());
    }

    /**
     * 404 means the weekday carries no template — never merely that nobody has
     * opened the day yet, since §7.1 materializes a templated future date on
     * demand.
     *
     * Both the template's weekday and the requested one are pinned. This test
     * previously created the factory's default template and asked for
     * `today + 1 year`, which is a Sunday whenever today is a Saturday — and
     * the factory's default weekday is Sunday, so the session materialized and
     * the endpoint correctly answered 200. The assertion was date-dependent,
     * not the endpoint.
     */
    public function test_by_date_returns_404_when_the_clinic_has_no_session_that_day(): void
    {
        $staff = $this->actingAsStaff();
        ScheduleTemplate::factory()->forClinic($staff->clinic)->onDay('sunday')->create();

        $mondayNextYear = Carbon::today()->addYear()->next(Carbon::MONDAY);

        $this->getJson('/api/v1/staff/sessions/by-date/'.$mondayNextYear->toDateString())
            ->assertNotFound()
            ->assertJsonPath('errors.code', 'NOT_FOUND');
    }

    public function test_by_date_never_reaches_another_clinics_session(): void
    {
        $foreign = SessionVisit::factory()->create();
        $this->actingAsStaff();

        // The date exists — but not for this clinic, so it is a 404, never data.
        $this->getJson('/api/v1/staff/sessions/by-date/'.$foreign->session_date)
            ->assertNotFound();
    }

    public function test_by_date_rejects_a_malformed_date_distinctly_from_an_empty_day(): void
    {
        $this->actingAsStaff();

        foreach (['not-a-date', '2026-13-45', '20260823'] as $bad) {
            $this->getJson('/api/v1/staff/sessions/by-date/'.$bad)
                ->assertStatus(422)
                ->assertJsonPath('errors.code', 'VALIDATION_FAILED');
        }
    }

    public function test_by_date_uses_the_clinic_timezone(): void
    {
        $staff = $this->actingAsStaff();
        $staff->clinic->update(['timezone' => 'Asia/Damascus']);

        $template = ScheduleTemplate::factory()->forClinic($staff->clinic)->create();
        $clinicToday = Carbon::now('Asia/Damascus')->startOfDay();

        SessionVisit::factory()->fromTemplate($template)
            ->onDate($clinicToday->toDateString())->create();

        $this->getJson('/api/v1/staff/sessions/by-date/'.$clinicToday->toDateString())
            ->assertOk();
    }

    public function test_the_old_session_list_endpoint_is_gone(): void
    {
        $this->actingAsStaff();

        $this->getJson('/api/v1/staff/sessions')->assertNotFound();
        $this->assertFalse(Route::has('api.v1.staff.sessions.index'));
    }

    public function test_a_cross_clinic_session_is_not_found(): void
    {
        $foreign = SessionVisit::factory()->create();
        $this->actingAsStaff();

        $this->getJson('/api/v1/staff/sessions/'.$foreign->id)->assertForbidden();
    }

    public function test_capacity_counters_follow_the_specification(): void
    {
        $staff = $this->actingAsStaff();
        $template = ScheduleTemplate::factory()->forClinic($staff->clinic)->withCapacity(3, 2)->create();
        $session = SessionVisit::factory()->fromTemplate($template)->create();

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->dailyChannel()->create();
        Visit::factory()->forSession($session)->cancelled()->create();

        $capacity = $this->getJson('/api/v1/staff/sessions/'.$session->id)
            ->assertOk()
            ->json('data.capacity');

        // Cancelled rows stop consuming capacity but keep their queue number.
        $this->assertSame(2, $capacity['booked_count']);
        $this->assertSame(1, $capacity['remaining_capacity']);
        $this->assertSame(1, $capacity['advance_count']);
        $this->assertSame(1, $capacity['daily_count']);
        $this->assertSame(1, $capacity['remaining_advance_quota']);
        $this->assertSame(0, $capacity['over_capacity_count']);
    }

    public function test_over_capacity_count_is_total_based_and_never_negative(): void
    {
        // Scheduling Spec §18.2 — total-based, superseding an earlier
        // Daily-based formulation, and reported as 0 rather than negative.
        $staff = $this->actingAsStaff();
        $template = ScheduleTemplate::factory()->forClinic($staff->clinic)->withCapacity(1, 1)->create();
        $session = SessionVisit::factory()->fromTemplate($template)->create();

        Visit::factory()->forSession($session)->create();

        $this->assertSame(
            0,
            $this->getJson('/api/v1/staff/sessions/'.$session->id)->json('data.capacity.over_capacity_count')
        );

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->create();

        $capacity = $this->getJson('/api/v1/staff/sessions/'.$session->id)->json('data.capacity');

        $this->assertSame(2, $capacity['over_capacity_count']);
        // Negative remaining is real information for staff, so it is not clamped.
        $this->assertSame(-2, $capacity['remaining_capacity']);
    }

    // ------------------------------------------------------------ queue view

    public function test_the_queue_is_ordered_by_the_internal_key_not_by_channel(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        // Interleave channels so a channel-based sort would produce a different
        // order. There is one unified queue per session (Spec §3 rules 1-2).
        Visit::factory()->forSession($session)->dailyChannel()->create();
        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->dailyChannel()->create();

        $items = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")
            ->assertOk()
            ->assertJsonPath('data.ordering', 'internal_queue_number_asc')
            ->json('data.items');

        $numbers = array_column($items, 'internal_queue_number');
        $sorted = $numbers;
        sort($sorted);

        $this->assertSame($sorted, $numbers);
        $this->assertSame(['daily', 'advance', 'daily'], array_column($items, 'booking_channel'));
    }

    public function test_the_queue_view_does_not_issue_a_query_per_visit(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        for ($i = 0; $i < 12; $i++) {
            Visit::factory()->forSession($session)->create();
        }

        \DB::enableQueryLog();
        \DB::flushQueryLog();

        $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->assertOk();

        $queries = array_column(\DB::getQueryLog(), 'query');
        \DB::disableQueryLog();

        // ExpectedTimeResolver::forVisit() reads `$visit->sessionVisit` and
        // `$session->clinic` for every one of the 12 visits above. If either
        // relation is lazy-loaded per row instead of reused from the
        // already-known route-bound session, `clinics` and the session's own
        // `visits` (for the ordered-keys/cascade load) are each queried once
        // per visit instead of once for the whole response.
        $clinicQueries = array_filter($queries, static fn (string $q): bool => str_contains($q, 'from `clinics`'));
        $this->assertCount(1, $clinicQueries, 'expected exactly one `clinics` query, got: '.implode(' | ', $clinicQueries));

        $sessionVisitLookups = array_filter($queries, static fn (string $q): bool => str_contains($q, 'from `session_visits`'));
        $this->assertCount(1, $sessionVisitLookups, 'expected exactly one `session_visits` lookup (route binding), got: '.implode(' | ', $sessionVisitLookups));
    }

    public function test_cancelled_appointments_are_hidden_and_release_their_number(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        Visit::factory()->forSession($session)->create();
        $cancelled = Visit::factory()->forSession($session)->cancelled()->create();
        Visit::factory()->forSession($session)->create();

        $visible = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.items');
        $this->assertCount(2, $visible);

        // The sequence legitimately has a gap where the cancelled row sits —
        // in the internal key and in the patient-facing number alike.
        $this->assertSame([1000, 3000], array_column($visible, 'internal_queue_number'));
        $this->assertSame([1, 3], array_column($visible, 'queue_number'));

        // The cancelled appointment is a record only (Spec §8.3.2): it keeps
        // its key as the memory of the place and holds no number.
        $this->assertNull($cancelled->fresh()->queue_number);
        $this->assertSame(2000, $cancelled->fresh()->sort_key);

        $withCancelled = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits?include_cancelled=1")
            ->json('data.items');
        $this->assertCount(3, $withCancelled);
        $this->assertSame([1, null, 3], array_column($withCancelled, 'queue_number'));
    }

    public function test_booking_origin_is_independent_of_booking_channel(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->dailyChannel()->bookedByStaff($staff)->create();

        $items = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.items');

        $this->assertNull($items[0]['booked_by_staff']);
        $this->assertSame('advance', $items[0]['booking_channel']);
        $this->assertSame($staff->id, $items[1]['booked_by_staff']['id']);
        $this->assertSame('daily', $items[1]['booking_channel']);
    }

    /**
     * Spec §12: available from the moment of booking, including in a session
     * that has not started. Rank comes from the internal key, so the second
     * appointment is exactly one consultation later than the first.
     *
     * Frozen at exactly the planned start (Spec §12.2b Decision A, 2026-09-21):
     * since a not-yet-started session's Expected Time now also incorporates
     * the session's *live* pre-start delay (previously pinned at nominal
     * throughout the pre-start wait — see
     * `DelayedSessionExpectedTimeReproductionTest::test_expected_time_reflects_live_pre_start_delay`
     * for that behavior itself), this test freezes "now" to the instant
     * nothing has elapsed yet, so it stays about what it always was: that an
     * unstarted session's queue carries a real, non-null Expected Time at
     * all — not about how the live delay term behaves, which has its own
     * dedicated coverage.
     */
    public function test_the_queue_carries_a_real_expected_time_per_appointment(): void
    {
        // Token issued after freezing "now" (§17's Sanctum token has a
        // real, short expiration — SANCTUM_EXPIRATION — unrelated to this
        // test, but freezing the clock to a future date *before* issuing it
        // would silently invalidate it against that expiry).
        $clinic = Clinic::factory()->create(['timezone' => 'Asia/Damascus']);
        $timezone = $clinic->timezone;
        $sessionDate = Carbon::today($timezone)->addDay()->toDateString();

        Carbon::setTestNow(Carbon::parse($sessionDate.' 09:00:00', $timezone));

        $staffMember = ClinicStaff::factory()->create(['clinic_id' => $clinic->id, 'role' => 'secretary', 'status' => 'active']);
        $staff = $this->actingAsStaff($staffMember);

        $session = SessionVisit::factory()->forClinic($staff->clinic)->create([
            'session_date' => $sessionDate,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'consultation_duration_minutes' => 15,
        ]);
        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->create();

        $items = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.items');

        $first = Carbon::parse($items[0]['expected_time'])->setTimezone($timezone);
        $second = Carbon::parse($items[1]['expected_time'])->setTimezone($timezone);

        $this->assertSame('09:00', $first->format('H:i'));
        $this->assertSame('09:15', $second->format('H:i'));

        Carbon::setTestNow();
    }

    /**
     * §12.7: no two appointments may share an Expected Time, and consecutive
     * ones stay at least one consultation duration apart.
     */
    public function test_no_two_appointments_share_an_expected_time(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create([
            'consultation_duration_minutes' => 20,
        ]);
        // Created one at a time: the factory derives each row's number and key
        // from the rows already stored, which count() would resolve in a batch.
        for ($i = 0; $i < 4; $i++) {
            Visit::factory()->forSession($session)->create();
        }

        $times = array_column(
            $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.items'),
            'expected_time'
        );

        $this->assertCount(4, array_unique($times));

        for ($i = 1; $i < count($times); $i++) {
            $this->assertGreaterThanOrEqual(
                20 * 60,
                Carbon::parse($times[$i])->getTimestamp() - Carbon::parse($times[$i - 1])->getTimestamp(),
            );
        }
    }

    /**
     * A cancelled appointment keeps its slot, so the appointment behind it does
     * not move earlier (§11, §13) — the no-pull-forward invariant seen from the
     * API.
     */
    public function test_a_cancellation_does_not_pull_the_next_appointment_forward(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create([
            'consultation_duration_minutes' => 15,
        ]);
        Visit::factory()->forSession($session)->create();
        $second = Visit::factory()->forSession($session)->create();
        $third = Visit::factory()->forSession($session)->create();

        $url = "/api/v1/staff/sessions/{$session->id}/visits";
        $before = collect($this->getJson($url)->json('data.items'))->firstWhere('id', $third->id);

        $second->update(['status' => 'cancelled']);

        $after = collect($this->getJson($url)->json('data.items'))->firstWhere('id', $third->id);

        $this->assertSame($before['expected_time'], $after['expected_time']);
    }

    /**
     * A finished appointment has nothing expected of it, but its slot still
     * counts for everyone behind it.
     */
    public function test_a_terminal_appointment_publishes_no_expected_time(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        Visit::factory()->forSession($session)->create(['status' => 'completed']);
        Visit::factory()->forSession($session)->create();

        $items = $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.items');

        $this->assertNull($items[0]['expected_time']);
        $this->assertNotNull($items[1]['expected_time']);
    }

    // ------------------------------------------------------------- lifecycle

    public function test_pause_and_resume_toggle_the_operational_state(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/pause")
            ->assertOk()->assertJsonPath('data.status', 'paused');

        $this->postJson("/api/v1/staff/sessions/{$session->id}/resume")
            ->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_manual_session_completion_is_not_exposed(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        // A session finishes by derivation, never by assertion — otherwise a day
        // could be closed while a patient is still waiting.
        $this->postJson("/api/v1/staff/sessions/{$session->id}/complete")->assertNotFound();
        $this->assertFalse(Route::has('api.v1.staff.sessions.complete'));
        $this->assertFalse($staff->can('complete', $session));

        $this->assertSame('open', $session->fresh()->status);
    }

    public function test_pause_touches_nothing_but_the_session_status(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $first = Visit::factory()->forSession($session)->create();
        $second = Visit::factory()->forSession($session)->called()->create();

        $before = [
            [$first->queue_number, $first->status],
            [$second->queue_number, $second->status],
        ];

        $this->postJson("/api/v1/staff/sessions/{$session->id}/pause")->assertOk();

        $after = [
            [$first->fresh()->queue_number, $first->fresh()->status],
            [$second->fresh()->queue_number, $second->fresh()->status],
        ];

        // No renumbering, no silent postponement, no status churn.
        $this->assertSame($before, $after);
    }

    /**
     * Resume auto-admits the next eligible patient if the room is free (same
     * as Start) — the one exception to "touches nothing but the session
     * status", per OPERATIONAL_MODEL_EXAMINE_NOW.md. It still renumbers and
     * re-keys nobody.
     */
    public function test_resume_auto_admits_the_next_eligible_patient_and_renumbers_nobody(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $first = Visit::factory()->forSession($session)->create();
        $second = Visit::factory()->forSession($session)->called()->create();
        $numbers = [$first->queue_number, $second->queue_number];

        $this->postJson("/api/v1/staff/sessions/{$session->id}/pause")->assertOk();
        $this->postJson("/api/v1/staff/sessions/{$session->id}/resume")->assertOk();

        $this->assertSame('in_progress', $first->fresh()->status);
        $this->assertSame('called', $second->fresh()->status);

        $this->assertSame($numbers[0], $first->fresh()->queue_number);
        $this->assertSame($numbers[1], $second->fresh()->queue_number);
    }

    public function test_repeating_pause_is_rejected_rather_than_applied_twice(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/pause")->assertOk();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/pause")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE')
            ->assertJsonPath('errors.details.current_status', 'paused');

        $this->assertSame('paused', $session->fresh()->status);
    }

    public function test_resume_is_rejected_on_a_session_that_is_not_paused(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/resume")
            ->assertStatus(409)
            ->assertJsonPath('errors.details.current_status', 'open');
    }

    public function test_pause_and_resume_are_denied_to_another_clinic(): void
    {
        $foreign = SessionVisit::factory()->create();
        $this->actingAsStaff();

        $this->postJson("/api/v1/staff/sessions/{$foreign->id}/pause")->assertForbidden();
        $this->postJson("/api/v1/staff/sessions/{$foreign->id}/resume")->assertForbidden();

        $this->assertSame('open', $foreign->fresh()->status);
    }

    /**
     * Postponement is built (§7.7) and staff may reach it; a timed-interruption
     * route remains absent because it is unnecessary rather than deferred —
     * pause/resume already bound an interruption (Spec §14.2).
     */
    public function test_postponement_is_permitted_and_no_interruption_route_exists(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->assertTrue($staff->can('adjust', $session));
        $this->postJson("/api/v1/staff/sessions/{$session->id}/interrupt")->assertNotFound();
    }

    public function test_staff_cannot_postpone_in_another_clinic(): void
    {
        $this->actingAsStaff();
        $foreign = SessionVisit::factory()->create();

        $this->postJson("/api/v1/staff/sessions/{$foreign->id}/postpone", [
            'mode' => 'single',
            'visit_id' => 1,
        ])->assertForbidden();
    }

    public function test_an_illegal_transition_reports_the_current_status(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->completed()->create();

        foreach (['pause', 'resume'] as $action) {
            $this->postJson("/api/v1/staff/sessions/{$session->id}/{$action}")
                ->assertStatus(409)
                ->assertJsonPath('errors.code', 'SESSION_NOT_ACTIVE')
                ->assertJsonPath('errors.details.current_status', 'completed');
        }
    }

    public function test_a_paused_session_stops_accepting_bookings(): void
    {
        $staff = $this->actingAsStaff();
        $template = ScheduleTemplate::factory()->forClinic($staff->clinic)->create();
        $session = SessionVisit::factory()->fromTemplate($template)->paused()->create();

        $patient = Patient::factory()->create();
        $token = app(ApiTokenService::class)->issueFor($patient, 'p', '127.0.0.1', ['*'])->accessToken;

        $sessions = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson("/api/v1/patient/clinics/{$staff->clinic_id}/availability/{$session->session_date}")
            ->assertOk()
            ->json('data.sessions');

        $this->assertFalse($sessions[0]['accepting_bookings']);
    }

    public function test_cancel_day_records_an_adjustment_and_cancels_the_appointments(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $visit = Visit::factory()->forSession($session)->create();
        $other = Visit::factory()->forSession($session)->completed()->create();
        $otherNumber = $other->queue_number;

        $this->postJson("/api/v1/staff/sessions/{$session->id}/cancel-day", [
            'action' => 'cancel_day',
            'reason' => 'ظرف طارئ للطبيب',
        ])
            ->assertOk()
            ->assertJsonPath('data.session.status', 'cancelled')
            ->assertJsonPath('data.adjustment.action', 'cancel_day')
            ->assertJsonPath('data.cancelled_visits_count', 1);

        // (A completed appointment is not counted, nor touched.)

        $this->assertDatabaseHas('session_adjustments', [
            'session_visit_id' => $session->id,
            'action' => 'cancel_day',
        ]);

        // A cancelled appointment is a record: it keeps its key and holds no
        // number (Spec §8.3.2) — also when a whole day is cancelled in one
        // query — while a finished appointment keeps its number untouched.
        $this->assertSame('cancelled', $visit->fresh()->status);
        $this->assertNull($visit->fresh()->queue_number);
        $this->assertSame(1000, $visit->fresh()->sort_key);
        $this->assertSame($otherNumber, $other->fresh()->queue_number);
    }

    /**
     * Cancelling the day and postponing are different operations with different
     * endpoints — §7.6 versus §7.7 — and cancel-day moves nobody. Sending a
     * postponement action here is a validation error, not a silently ignored
     * value. (Renamed from `test_postponing_is_rejected`, which read as though
     * postponement were refused everywhere; it is implemented, at its own route.)
     */
    public function test_the_cancel_day_endpoint_does_not_accept_a_postponement_action(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/cancel-day", [
            'action' => 'postpone_day',
            'reason' => 'x',
        ])->assertStatus(422);
    }

    // ----------------------------------------------------------- visit status

    public function test_status_transitions_never_change_a_queue_number(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);

        $visit = Visit::factory()->forSession($session)->create();
        $neighbour = Visit::factory()->forSession($session)->create();
        $numbers = [$visit->queue_number, $neighbour->queue_number];

        // in_progress is reached through examine-now, not the generic status
        // endpoint (see the "examine now" test group below).
        $this->postJson("/api/v1/staff/visits/{$visit->id}/examine-now")
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'completed');

        $this->assertSame($numbers[0], $visit->fresh()->queue_number);
        $this->assertSame($numbers[1], $neighbour->fresh()->queue_number);
    }

    public function test_status_is_allowlisted_and_transitions_are_validated(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'booked'])
            ->assertStatus(422);

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'cancelled'])
            ->assertStatus(422);

        // There is no "call" step any more: `called` cannot be set by any
        // client, and `in_progress` is reachable only through examine-now.
        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'called'])
            ->assertStatus(422);

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'in_progress'])
            ->assertStatus(422);

        // booked -> completed skips the queue; not a legal transition.
        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'completed'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION');
    }

    public function test_a_late_patient_is_deferred_and_keeps_their_number(): void
    {
        // Spec §10: deferred means "turn passed, patient present and waiting".
        // The visit starts in `called` here only to prove a legacy row already
        // in that status (from before this operational-model change) still
        // works normally — nothing in the current flow ever produces it again.
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $visit = Visit::factory()->forSession($session)->called()->create();
        $number = $visit->queue_number;

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'deferred'])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'deferred');

        $this->assertSame($number, $visit->fresh()->queue_number);

        // "Examine now" is status-only.
        $this->postJson("/api/v1/staff/visits/{$visit->id}/examine-now")
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');

        $this->assertSame($number, $visit->fresh()->queue_number);
    }

    // ------------------------------------------------------------ examine now

    public function test_examine_now_starts_an_eligible_visit_with_no_current_patient(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $visit = Visit::factory()->forSession($session)->create();

        $response = $this->postJson("/api/v1/staff/visits/{$visit->id}/examine-now")
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');

        $this->assertNotNull($response->json('data.visit.started_at'));
        $this->assertSame($visit->id, $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")
            ->json('data.current_patient.id'));
    }

    public function test_examine_now_is_refused_when_another_visit_is_already_current(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $current = Visit::factory()->forSession($session)->inProgress()->create(['attendee_name' => 'أحمد']);
        $target = Visit::factory()->forSession($session)->create(['attendee_name' => 'سامر']);

        $this->postJson("/api/v1/staff/visits/{$target->id}/examine-now")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CURRENT_PATIENT_EXISTS')
            ->assertJsonPath('errors.details.current_patient.visit_id', $current->id)
            ->assertJsonPath('errors.details.current_patient.name', 'أحمد')
            ->assertJsonPath('errors.details.target_patient.visit_id', $target->id)
            ->assertJsonPath('errors.details.target_patient.name', 'سامر');

        $this->assertSame('in_progress', $current->fresh()->status);
        $this->assertSame('booked', $target->fresh()->status);
    }

    public function test_examine_now_with_confirmation_ends_the_current_patient_and_starts_the_target(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $current = Visit::factory()->forSession($session)->inProgress()->create();
        $target = Visit::factory()->forSession($session)->create();
        $currentNumber = $current->queue_number;
        $targetNumber = $target->queue_number;

        $this->postJson("/api/v1/staff/visits/{$target->id}/examine-now", ['confirm_end_current' => true])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');

        $this->assertSame('completed', $current->fresh()->status);
        $this->assertNotNull($current->fresh()->ended_at);
        $this->assertSame('in_progress', $target->fresh()->status);

        // Ending the replaced patient and starting the new one renumbers neither.
        $this->assertSame($currentNumber, $current->fresh()->queue_number);
        $this->assertSame($targetNumber, $target->fresh()->queue_number);
    }

    public function test_at_most_one_visit_can_be_in_progress_at_once(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $a = Visit::factory()->forSession($session)->create();
        $b = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$a->id}/examine-now")->assertOk();
        $this->postJson("/api/v1/staff/visits/{$b->id}/examine-now")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CURRENT_PATIENT_EXISTS');

        $inProgressCount = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'in_progress')
            ->count();

        $this->assertSame(1, $inProgressCount);
    }

    public function test_examine_now_is_rejected_for_a_finished_visit(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);

        foreach (['completed', 'cancelled', 'noShow'] as $state) {
            $visit = Visit::factory()->forSession($session)->{$state}()->create();

            $this->postJson("/api/v1/staff/visits/{$visit->id}/examine-now")
                ->assertStatus(409)
                ->assertJsonPath('errors.code', 'INVALID_STATUS_TRANSITION');
        }
    }

    public function test_did_not_attend_is_reachable_directly_from_in_progress(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->inProgress()->create();

        $this->patchJson("/api/v1/staff/visits/{$visit->id}/status", ['status' => 'no_show'])
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'no_show')
            ->assertJsonPath('data.visit.queue_number', null)
            ->assertJsonPath('data.visit.internal_queue_number', 1000);

        // A no-show leaves its place: the record keeps the key, not the number.
        $this->assertNull($visit->fresh()->queue_number);
        $this->assertSame(1000, $visit->fresh()->sort_key);
    }

    public function test_examine_now_is_denied_to_another_clinic(): void
    {
        $foreignSession = SessionVisit::factory()->create();
        $foreignVisit = Visit::factory()->forSession($foreignSession)->create();

        $this->actingAsStaff();

        $this->postJson("/api/v1/staff/visits/{$foreignVisit->id}/examine-now")->assertForbidden();

        $this->assertSame('booked', $foreignVisit->fresh()->status);
    }

    // ------------------------------------------------------- auto-advance

    /**
     * "End consultation" auto-advances the queue: the next eligible visit by
     * internal ordering key becomes current with no separate staff action.
     */
    public function test_completing_the_current_patient_auto_admits_the_next_by_internal_order(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $current = Visit::factory()->forSession($session)->inProgress()->create();
        $next = Visit::factory()->forSession($session)->create();
        $numbers = [$current->queue_number, $next->queue_number];
        $keys = [$current->sort_key, $next->sort_key];

        $this->patchJson("/api/v1/staff/visits/{$current->id}/status", ['status' => 'completed'])
            ->assertOk();

        $this->assertSame('completed', $current->fresh()->status);
        $this->assertSame('in_progress', $next->fresh()->status);
        $this->assertNotNull($next->fresh()->started_at);

        // No renumbering and no re-keying as a side effect of auto-advance.
        $this->assertSame($numbers[0], $current->fresh()->queue_number);
        $this->assertSame($numbers[1], $next->fresh()->queue_number);
        $this->assertSame($keys[0], $current->fresh()->sort_key);
        $this->assertSame($keys[1], $next->fresh()->sort_key);
    }

    /**
     * Auto-admission respects internal ordering key, not creation order.
     */
    public function test_auto_advance_admits_in_internal_order_not_creation_order(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $current = Visit::factory()->forSession($session)->inProgress()->create();
        $later = Visit::factory()->forSession($session)->create();
        $earlier = Visit::factory()->forSession($session)->create();
        // Force `$earlier`'s internal key ahead of `$later`'s, independent of
        // creation order.
        $earlier->forceFill(['sort_key' => $later->sort_key - 500])->save();

        $this->patchJson("/api/v1/staff/visits/{$current->id}/status", ['status' => 'completed'])
            ->assertOk();

        $this->assertSame('in_progress', $earlier->fresh()->status);
        $this->assertSame('booked', $later->fresh()->status);
    }

    /**
     * "Did not attend" only frees the room. Nothing is auto-admitted; staff
     * choose who is next via examine-now.
     */
    public function test_did_not_attend_frees_the_room_without_auto_advancing(): void
    {
        $staff = $this->actingAsStaff();
        $session = $this->startedSession($staff);
        $current = Visit::factory()->forSession($session)->inProgress()->create();
        $waiting = Visit::factory()->forSession($session)->create();

        $this->patchJson("/api/v1/staff/visits/{$current->id}/status", ['status' => 'no_show'])
            ->assertOk();

        $this->assertSame('no_show', $current->fresh()->status);
        $this->assertSame('booked', $waiting->fresh()->status, 'no_show must never auto-admit the next patient.');

        $this->assertNull(
            $this->getJson("/api/v1/staff/sessions/{$session->id}/visits")->json('data.current_patient'),
        );

        // Staff can still explicitly examine the waiting patient afterwards.
        $this->postJson("/api/v1/staff/visits/{$waiting->id}/examine-now")
            ->assertOk()
            ->assertJsonPath('data.visit.status', 'in_progress');
    }

    /**
     * Starting a session admits the first eligible waiting patient
     * automatically — no "Examine now" needed for the very first patient.
     */
    public function test_starting_a_session_admits_the_first_eligible_patient(): void
    {
        $staff = $this->actingAsStaff();
        $timezone = $staff->clinic->timezone ?: config('app.timezone');

        Carbon::setTestNow(Carbon::parse(Carbon::today($timezone)->toDateString().' 09:00:00', $timezone));

        $session = SessionVisit::factory()->create([
            'clinic_id' => $staff->clinic_id,
            'session_date' => Carbon::today($timezone)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
        ]);
        $first = Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/start")->assertOk();

        $this->assertSame('in_progress', $first->fresh()->status);
        $this->assertNotNull($first->fresh()->started_at);

        Carbon::setTestNow();
    }

    /**
     * Resuming a paused session admits the next eligible patient if the room
     * is free — the same auto-advance as starting.
     */
    public function test_resuming_a_paused_session_admits_the_next_eligible_patient(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->paused()->create([
            'actual_started_at' => now()->subHour(),
        ]);
        $next = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/sessions/{$session->id}/resume")->assertOk();

        $this->assertSame('in_progress', $next->fresh()->status);
    }

    public function test_staff_cancellation_keeps_the_reason_it_is_given_and_renumbers_nobody(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();
        $neighbour = Visit::factory()->forSession($session)->create();
        $neighbourNumber = $neighbour->queue_number;

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", [
            'cancellation_reason' => 'المريض اعتذر عن الحضور',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'المريض اعتذر عن الحضور')
            // The internal ordering key, never a number the row no longer holds.
            ->assertJsonPath('data.internal_queue_number', 1000)
            ->assertJsonPath('data.queue_number', null);

        $this->assertSame('المريض اعتذر عن الحضور', $visit->fresh()->cancellation_reason);
        $this->assertNull($visit->fresh()->queue_number);
        $this->assertSame($neighbourNumber, $neighbour->fresh()->queue_number);
    }

    /**
     * The reason is optional (STAFF_API_DOCS.md §8.2): omitted, null, empty and
     * whitespace-only all cancel the appointment and store no reason.
     */
    public function test_staff_cancellation_needs_no_reason(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $neighbour = Visit::factory()->forSession($session)->create();
        $neighbourNumber = $neighbour->queue_number;

        $payloads = [
            'omitted' => [],
            'null' => ['cancellation_reason' => null],
            'empty' => ['cancellation_reason' => ''],
            'whitespace' => ['cancellation_reason' => '   '],
        ];

        foreach ($payloads as $case => $payload) {
            $visit = Visit::factory()->forSession($session)->create();

            $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", $payload)
                ->assertOk()
                ->assertJsonPath('data.status', 'cancelled')
                ->assertJsonPath('data.cancellation_reason', null)
                ->assertJsonPath('data.queue_number', null);

            $fresh = $visit->fresh();
            $this->assertSame('cancelled', $fresh->status, "case: {$case}");
            $this->assertNull($fresh->cancellation_reason, "case: {$case}");
            $this->assertNull($fresh->queue_number, "case: {$case}");
        }

        $this->assertSame($neighbourNumber, $neighbour->fresh()->queue_number, 'Nobody else is renumbered.');
    }

    public function test_a_given_cancellation_reason_is_still_validated(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", [
            'cancellation_reason' => str_repeat('م', 256),
        ])->assertStatus(422)->assertJsonPath('errors.code', 'VALIDATION_FAILED');

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel", [
            'cancellation_reason' => ['not', 'a', 'string'],
        ])->assertStatus(422)->assertJsonPath('errors.code', 'VALIDATION_FAILED');

        $this->assertSame('booked', $visit->fresh()->status, 'A refused request cancels nothing.');
    }

    public function test_cancelling_an_already_cancelled_appointment_is_still_refused_without_a_reason(): void
    {
        $staff = $this->actingAsStaff();
        $session = SessionVisit::factory()->forClinic($staff->clinic)->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel")->assertOk();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CANCELLATION_NOT_ALLOWED');
    }

    public function test_a_visit_in_another_clinic_cannot_be_touched(): void
    {
        $foreignSession = SessionVisit::factory()->create();
        $foreignVisit = Visit::factory()->forSession($foreignSession)->create();

        $this->actingAsStaff();

        $this->patchJson("/api/v1/staff/visits/{$foreignVisit->id}/status", ['status' => 'deferred'])
            ->assertForbidden();

        // With and without a reason: making the reason optional must not turn
        // a refused request into one that is checked less strictly.
        $this->postJson("/api/v1/staff/visits/{$foreignVisit->id}/cancel", ['cancellation_reason' => 'x'])
            ->assertForbidden();
        $this->postJson("/api/v1/staff/visits/{$foreignVisit->id}/cancel")
            ->assertForbidden();

        $this->assertSame('booked', $foreignVisit->fresh()->status);
    }

    public function test_cancelling_without_a_reason_still_requires_a_staff_token(): void
    {
        $session = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($session)->create();

        $this->postJson("/api/v1/staff/visits/{$visit->id}/cancel")->assertUnauthorized();

        $patient = Patient::factory()->create();
        $token = app(ApiTokenService::class)->issueFor($patient, 'p', '127.0.0.1', ['*'])->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/staff/visits/{$visit->id}/cancel")
            ->assertUnauthorized();

        $this->assertSame('booked', $visit->fresh()->status);
    }

    // ------------------------------------------------------------- patients

    public function test_the_patient_roster_is_clinic_scoped_and_omits_the_reserved_score(): void
    {
        $staff = $this->actingAsStaff();

        ClinicPatient::factory()->forClinic($staff->clinic)->create();
        ClinicPatient::factory()->create(); // another clinic

        $response = $this->getJson('/api/v1/staff/patients')->assertOk();

        $this->assertCount(1, $response->json('data.items'));

        // Spec §19: no_show_score is reserved, entirely unused, and must not
        // appear in any API response.
        $this->assertStringNotContainsString('no_show_score', $response->getContent());
    }

    public function test_the_roster_can_be_searched_and_filtered(): void
    {
        $staff = $this->actingAsStaff();

        $target = Patient::factory()->create(['full_name' => 'سامر خليل']);
        ClinicPatient::factory()->forClinic($staff->clinic)->forPatient($target)->create();
        ClinicPatient::factory()->forClinic($staff->clinic)->banned()->create();

        $this->assertCount(1, $this->getJson('/api/v1/staff/patients?q=سامر')->json('data.items'));
        $this->assertCount(1, $this->getJson('/api/v1/staff/patients?status=banned')->json('data.items'));
    }

    public function test_a_patient_record_from_another_clinic_is_not_found(): void
    {
        $foreign = ClinicPatient::factory()->create();
        $this->actingAsStaff();

        $this->getJson('/api/v1/staff/patients/'.$foreign->id)->assertForbidden();
    }

    // -------------------------------------------------------------- deferrals

    /**
     * Postponement creates appointments on its different-day path, so it must
     * carry the idempotency middleware for the same reason booking does: a
     * client that times out cannot tell whether the move landed.
     */
    public function test_the_postpone_route_exists_and_is_idempotent(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($candidate) => str_contains($candidate->uri(), 'postpone'));

        $this->assertNotNull($route, 'The postponement route should exist (§7.7).');
        $this->assertContains('idempotent', $route->gatherMiddleware());
    }

    public function test_a_patient_token_cannot_reach_any_staff_route(): void
    {
        $patient = Patient::factory()->create();
        $token = app(ApiTokenService::class)->issueFor($patient, 'p', '127.0.0.1', ['*'])->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/staff/me')
            ->assertUnauthorized();
    }

    public function test_an_inactive_staff_member_authorizes_nothing(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);
        $this->actingAsStaff($staff);

        $staff->update(['status' => 'inactive']);

        $this->getJson("/api/v1/staff/clinics/{$staff->clinic_id}/settings")->assertForbidden();
    }
}

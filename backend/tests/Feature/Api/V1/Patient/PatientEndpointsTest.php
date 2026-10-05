<?php

namespace Tests\Feature\Api\V1\Patient;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Database\Factories\GovernorateFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PatientEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsPatient(?Patient $patient = null): Patient
    {
        // See StaffEndpointsTest: Sanctum memoises the resolved user, so guard
        // state must be cleared when a test switches principals.
        Auth::forgetGuards();

        $patient ??= Patient::factory()->create();

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'patient-endpoint-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
    }

    /**
     * Today in the clinic's own timezone — the same basis the server uses.
     * Deriving it any other way makes these assertions depend on the server and
     * clinic zones happening to agree, which they do not near midnight.
     */
    private function clinicToday(Clinic $clinic): Carbon
    {
        return Carbon::now($clinic->timezone ?: config('app.timezone'))->startOfDay();
    }

    /**
     * Distinct sessions at one clinic, on consecutive weeks.
     *
     * `visits` enforces UNIQUE(session_visit_id, clinic_patient_id, is_active) —
     * one live booking per patient per session — so a patient with several
     * appointments necessarily has them in different sessions.
     *
     * @return list<SessionVisit>
     */
    private function sessionsForOneClinic(int $count): array
    {
        $template = ScheduleTemplate::factory()->create();
        $date = Carbon::today()->next(Carbon::SUNDAY);

        $sessions = [];

        for ($i = 0; $i < $count; $i++) {
            $sessions[] = SessionVisit::factory()
                ->fromTemplate($template)
                ->onDate($date->copy()->addWeeks($i)->toDateString())
                ->create();
        }

        return $sessions;
    }

    public function test_profile_is_enveloped_and_hides_the_raw_verification_timestamp(): void
    {
        $patient = $this->actingAsPatient();

        $response = $this->getJson('/api/v1/patient/me')->assertOk();

        $response->assertJsonPath('data.id', $patient->id)
            ->assertJsonPath('data.is_phone_verified', true);

        $this->assertArrayNotHasKey('phone_verified_at', $response->json('data'));
    }

    public function test_profile_can_be_updated(): void
    {
        $this->actingAsPatient();
        $governorate = GovernorateFactory::ensure('Damascus');

        $this->patchJson('/api/v1/patient/me', [
            'full_name' => 'سامر خليل',
            'date_of_birth' => '1988-04-12',
            'gender' => 'male',
            'governorate_id' => $governorate->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.full_name', 'سامر خليل')
            ->assertJsonPath('data.governorate.code', 'Damascus');
    }

    public function test_changing_the_phone_through_the_profile_is_rejected(): void
    {
        $this->actingAsPatient();

        $this->patchJson('/api/v1/patient/me', [
            'full_name' => 'سامر خليل',
            'phone' => '+963999999999',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'VALIDATION_FAILED');
    }

    public function test_an_inactive_governorate_is_rejected(): void
    {
        $this->actingAsPatient();
        $governorate = GovernorateFactory::ensure('Homs');
        $governorate->update(['is_active' => false]);

        $this->patchJson('/api/v1/patient/me', [
            'full_name' => 'سامر خليل',
            'governorate_id' => $governorate->id,
        ])->assertStatus(422);
    }

    public function test_availability_returns_the_configured_window_of_bookable_days(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create(['advance_booking_window_days' => 3]);

        foreach (['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'] as $day) {
            ScheduleTemplate::factory()->forClinic($clinic)->onDay($day)->create();
        }

        $response = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")->assertOk();

        $response->assertJsonPath('data.window_days', 3)
            ->assertJsonPath('data.no_availability', false);

        $this->assertCount(3, $response->json('data.days'));
    }

    public function test_a_day_with_no_template_is_absent_and_does_not_consume_a_window_slot(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create(['advance_booking_window_days' => 2]);

        ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        // Two Sundays, a fortnight apart — untemplated days in between are
        // skipped without eating into the window of two.
        $this->assertCount(2, $days);
        $this->assertSame(['sunday', 'sunday'], array_column($days, 'day_of_week'));
    }

    public function test_a_full_day_is_skipped_without_consuming_a_window_slot(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create(['advance_booking_window_days' => 1]);

        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay('sunday')->withCapacity(1, 1)->create();

        $firstSunday = Carbon::today()->next(Carbon::SUNDAY);

        $session = SessionVisit::factory()->fromTemplate($template)
            ->onDate($firstSunday->toDateString())->create();

        Visit::factory()->forSession($session)->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        $this->assertCount(1, $days);
        // The full Sunday is skipped; the next one is offered instead.
        $this->assertNotSame($firstSunday->toDateString(), $days[0]['date']);
    }

    public function test_availability_carries_no_scheduling_values(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()->forClinic($clinic)->create();

        $response = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")->assertOk();
        $body = $response->getContent();

        // Distribution, queue numbering, and Expected Time are not implemented.
        // Availability is capacity information and nothing else.
        $this->assertStringNotContainsString('expected_time', $body);
        $this->assertStringNotContainsString('queue_number', $body);
        $this->assertStringNotContainsString('slot', $body);
    }

    public function test_an_unmaterialised_session_reports_a_null_id_and_creates_no_row(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()->forClinic($clinic)->create();

        $days = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")
            ->assertOk()
            ->json('data.days');

        $this->assertNull($days[0]['sessions'][0]['session_visit_id']);
        // A GET must never create rows as a side effect.
        $this->assertDatabaseCount('session_visits', 0);
    }

    public function test_a_session_past_its_planned_end_still_accepts_bookings(): void
    {
        // Scheduling Spec §15: the planned end is a reference, never a deadline.
        $this->actingAsPatient();

        $clinic = Clinic::factory()->create();
        $today = $this->clinicToday($clinic);

        // A session whose planned end has long since passed.
        $template = ScheduleTemplate::factory()->forClinic($clinic)
            ->onDay(strtolower($today->englishDayOfWeek))
            ->between('00:01:00', '00:02:00')
            ->create();

        SessionVisit::factory()->fromTemplate($template)->onDate($today->toDateString())->create();

        $sessions = $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$today->toDateString()}")
            ->assertOk()
            ->json('data.sessions');

        $this->assertTrue($sessions[0]['accepting_bookings']);
    }

    public function test_date_drill_down_rejects_past_and_beyond_horizon_dates(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create();
        $today = $this->clinicToday($clinic);

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/".$today->copy()->subDay()->toDateString())
            ->assertStatus(422);

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/".$today->copy()->addDays(200)->toDateString())
            ->assertStatus(422);

        // Today itself must be accepted — the regression this guards is a
        // timezone comparison that rejected the clinic's own current date.
        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/".$today->toDateString())
            ->assertOk();

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/not-a-date")
            ->assertStatus(422);
    }

    public function test_a_templated_but_unworked_date_returns_an_empty_session_list(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create();
        ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')->create();

        $monday = Carbon::today()->next(Carbon::MONDAY);

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability/{$monday->toDateString()}")
            ->assertOk()
            ->assertJsonPath('data.sessions', []);
    }

    public function test_availability_for_an_unsubscribed_clinic_is_forbidden(): void
    {
        $this->actingAsPatient();
        $clinic = Clinic::factory()->create(['status' => 'inactive']);

        $this->getJson("/api/v1/patient/clinics/{$clinic->id}/availability")->assertForbidden();
    }

    public function test_a_patient_sees_only_their_own_appointments(): void
    {
        $mine = Patient::factory()->create();
        $theirs = Patient::factory()->create();
        $session = SessionVisit::factory()->create();

        Visit::factory()->forSession($session)->forPatient($mine)->create();
        Visit::factory()->forSession($session)->forPatient($theirs)->create();

        $this->actingAsPatient($mine);

        $items = $this->getJson('/api/v1/patient/visits')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
    }

    public function test_the_visit_list_returns_only_active_appointments(): void
    {
        // This endpoint is the patient's active-appointments list, not a history:
        // completed, no-show and cancelled records are excluded, and no history
        // endpoint has been approved.
        $patient = Patient::factory()->create();
        $sessions = $this->sessionsForOneClinic(7);

        Visit::factory()->forSession($sessions[0])->forPatient($patient)->create();
        Visit::factory()->forSession($sessions[1])->forPatient($patient)->called()->create();
        Visit::factory()->forSession($sessions[2])->forPatient($patient)->inProgress()->create();
        Visit::factory()->forSession($sessions[3])->forPatient($patient)->deferred()->create();
        Visit::factory()->forSession($sessions[4])->forPatient($patient)->completed()->create();
        Visit::factory()->forSession($sessions[5])->forPatient($patient)->noShow()->create();
        Visit::factory()->forSession($sessions[6])->forPatient($patient)->cancelled()->create();

        $this->actingAsPatient($patient);

        $statuses = array_column(
            $this->getJson('/api/v1/patient/visits')->assertOk()->json('data.items'),
            'status'
        );

        sort($statuses);

        // `late`, not `deferred`: the internal term is staff-facing and must
        // never reach a patient (CLAUDE.md §6, PATIENT_API_DOCS §9).
        $this->assertSame(['booked', 'called', 'in_progress', 'late'], $statuses);
    }

    public function test_a_deferred_appointment_is_active_because_the_patient_is_waiting(): void
    {
        // Scheduling Spec §10: deferred means "turn passed, patient present and
        // waiting" — very much an appointment in progress from their side.
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create();
        Visit::factory()->forSession($session)->forPatient($patient)->deferred()->create();

        $this->actingAsPatient($patient);

        $response = $this->getJson('/api/v1/patient/visits')->assertOk();

        $response->assertJsonPath('data.items.0.status', 'late');
        $this->assertStringNotContainsString('deferred', $response->getContent());
    }

    public function test_a_patient_filters_late_appointments_by_the_safe_term(): void
    {
        $patient = Patient::factory()->create();
        $sessions = $this->sessionsForOneClinic(2);

        Visit::factory()->forSession($sessions[0])->forPatient($patient)->create();
        Visit::factory()->forSession($sessions[1])->forPatient($patient)->deferred()->create();

        $this->actingAsPatient($patient);

        $items = $this->getJson('/api/v1/patient/visits?status=late')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('late', $items[0]['status']);

        // The internal term is not accepted as input either — a patient client
        // should never learn it exists.
        $this->getJson('/api/v1/patient/visits?status=deferred')->assertStatus(422);
    }

    public function test_history_statuses_are_rejected_as_filter_values(): void
    {
        // A 422 rather than a silently empty list, so a client is told the value
        // is not part of this contract.
        $this->actingAsPatient();

        foreach (['completed', 'no_show', 'cancelled'] as $status) {
            $this->getJson('/api/v1/patient/visits?status='.$status)
                ->assertStatus(422)
                ->assertJsonPath('errors.code', 'VALIDATION_FAILED');
        }

        foreach (['booked', 'called', 'in_progress', 'late'] as $status) {
            $this->getJson('/api/v1/patient/visits?status='.$status)->assertOk();
        }
    }

    public function test_filtering_by_an_active_status_narrows_the_list(): void
    {
        $patient = Patient::factory()->create();
        $sessions = $this->sessionsForOneClinic(2);

        Visit::factory()->forSession($sessions[0])->forPatient($patient)->create();
        Visit::factory()->forSession($sessions[1])->forPatient($patient)->called()->create();

        $this->actingAsPatient($patient);

        $items = $this->getJson('/api/v1/patient/visits?status=called')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('called', $items[0]['status']);
    }

    public function test_a_cancelled_appointment_disappears_from_the_list(): void
    {
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        $this->actingAsPatient($patient);

        $this->assertCount(1, $this->getJson('/api/v1/patient/visits')->json('data.items'));

        $this->postJson("/api/v1/patient/visits/{$visit->id}/cancel")->assertOk();

        $this->assertSame([], $this->getJson('/api/v1/patient/visits')->json('data.items'));
    }

    public function test_the_active_list_never_leaks_another_patients_appointment(): void
    {
        $mine = Patient::factory()->create();
        $theirs = Patient::factory()->create();
        $sessions = $this->sessionsForOneClinic(2);

        Visit::factory()->forSession($sessions[0])->forPatient($mine)->create();
        Visit::factory()->forSession($sessions[0])->forPatient($theirs)->called()->create();
        Visit::factory()->forSession($sessions[1])->forPatient($theirs)->deferred()->create();

        $this->actingAsPatient($mine);

        $items = $this->getJson('/api/v1/patient/visits')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('booked', $items[0]['status']);
    }

    /**
     * Spec §5 and §12: both are real values from the moment of booking. The
     * former assertion that they were null described the removed queue run.
     */
    /**
     * Frozen at exactly the planned start (Spec §12.2b Decision A,
     * 2026-09-21): a not-yet-started session's Expected Time now also
     * incorporates the session's live pre-start delay rather than staying
     * pinned at nominal — freezing "now" to the instant nothing has elapsed
     * yet keeps this test about what it always was (a real, non-null
     * queue_number/expected_time before Start), not about the live delay
     * term itself, which has its own dedicated coverage.
     */
    public function test_a_patient_payload_carries_a_real_queue_number_and_expected_time(): void
    {
        $timezone = 'Asia/Damascus';
        $sessionDate = Carbon::today($timezone)->addDay()->toDateString();

        Carbon::setTestNow(Carbon::parse($sessionDate.' 09:00:00', $timezone));

        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create([
            'session_date' => $sessionDate,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'consultation_duration_minutes' => 15,
        ]);
        $session->clinic()->update(['timezone' => $timezone]);
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        $this->actingAsPatient($patient);

        $response = $this->getJson('/api/v1/patient/visits/'.$visit->id)->assertOk();

        $this->assertSame($visit->queue_number, $response->json('data.queue_number'));
        $this->assertSame(
            '09:00',
            Carbon::parse($response->json('data.expected_time'))
                ->setTimezone($session->clinic->timezone)
                ->format('H:i'),
        );

        Carbon::setTestNow();
    }

    public function test_patient_payload_reports_accruing_pre_start_session_state(): void
    {
        $timezone = 'Asia/Damascus';
        $sessionDate = Carbon::today($timezone)->toDateString();
        Carbon::setTestNow(Carbon::parse($sessionDate.' 09:07:00', $timezone));

        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->today()->create([
            'session_date' => $sessionDate,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
        ]);
        $session->clinic()->update(['timezone' => $timezone]);
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        $this->actingAsPatient($patient);

        $response = $this->getJson('/api/v1/patient/visits/'.$visit->id)->assertOk();

        $this->assertArrayNotHasKey('session_state', $response->json('data.session'));
        $this->assertSame([
            'doctor_started' => false,
            'delay_minutes' => 5,
            'message' => 'لم يبدأ الطبيب باستقبال المرضى بعد.',
        ], $response->json('data.session_state'));

        Carbon::setTestNow();
    }

    public function test_patient_payload_freezes_session_delay_after_start(): void
    {
        $timezone = 'Asia/Damascus';
        $sessionDate = Carbon::today($timezone)->toDateString();
        Carbon::setTestNow(Carbon::parse($sessionDate.' 09:30:00', $timezone));

        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->today()->create([
            'session_date' => $sessionDate,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
        ]);
        $session->clinic()->update(['timezone' => $timezone]);
        $session->forceFill([
            'actual_started_at' => Carbon::parse($sessionDate.' 09:07:00', $timezone),
            'accumulated_delay_seconds' => 5 * 60,
        ])->save();
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        $this->actingAsPatient($patient);

        $response = $this->getJson('/api/v1/patient/visits/'.$visit->id)->assertOk();

        $this->assertSame([
            'doctor_started' => true,
            'delay_minutes' => 5,
            'message' => 'بدأ الطبيب باستقبال المرضى.',
        ], $response->json('data.session_state'));

        Carbon::setTestNow();
    }

    /**
     * §8.5's one unnumbered case: an insertion between two numbered
     * appointments has no number of its own but does hold an ordering key, so
     * it still has an Expected Time. The client shows the approved copy for the
     * missing number rather than a placeholder.
     */
    public function test_an_inserted_patient_has_no_number_but_still_has_a_time(): void
    {
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create(['consultation_duration_minutes' => 15]);

        Visit::factory()->forSession($session)->create();
        Visit::factory()->forSession($session)->create();

        $inserted = Visit::factory()->forSession($session)->forPatient($patient)->create([
            'queue_number' => null,
            'sort_key' => 1500,
        ]);

        $this->actingAsPatient($patient);

        $response = $this->getJson('/api/v1/patient/visits/'.$inserted->id)->assertOk();

        $this->assertNull($response->json('data.queue_number'));
        $this->assertNotNull($response->json('data.expected_time'));
    }

    public function test_another_patients_appointment_is_not_readable(): void
    {
        $theirs = Patient::factory()->create();
        $session = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($session)->forPatient($theirs)->create();

        $this->actingAsPatient();

        $this->getJson('/api/v1/patient/visits/'.$visit->id)->assertForbidden();
    }

    public function test_a_patient_can_cancel_their_own_appointment_without_renumbering_anyone(): void
    {
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create();

        $mine = Visit::factory()->forSession($session)->forPatient($patient)->create();
        $other = Visit::factory()->forSession($session)->create();
        $otherNumber = $other->queue_number;

        $this->actingAsPatient($patient);

        $this->postJson("/api/v1/patient/visits/{$mine->id}/cancel", ['reason' => 'ظرف طارئ'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        // The cancelled row becomes a record and gives its number up to the
        // place (Spec §8.3.2); nobody else is renumbered.
        $this->assertNull($mine->fresh()->queue_number);
        $this->assertSame($otherNumber, $other->fresh()->queue_number);
    }

    public function test_a_patient_cannot_cancel_an_appointment_already_in_progress(): void
    {
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create();
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->inProgress()->create();

        $this->actingAsPatient($patient);

        $this->postJson("/api/v1/patient/visits/{$visit->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'CANCELLATION_NOT_ALLOWED');
    }

    /**
     * Replaces an earlier case asserting booking creation was absent. It is now
     * built (Spec §4), so what matters is that it is reachable and guarded:
     * behaviour is covered in Tests\Feature\Booking.
     */
    public function test_booking_creation_is_exposed_and_authenticated(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => in_array('POST', $route->methods(), true)
                && $route->uri() === 'api/v1/patient/visits');

        $this->assertNotNull($route, 'Patient booking creation must be routed (Spec §4).');
        $this->assertContains('auth:patient', $route->gatherMiddleware());
        $this->assertContains('patient.verified', $route->gatherMiddleware());
    }
}

<?php

namespace Tests\Feature\Realtime;

use App\Events\SessionLifecycleChanged;
use App\Events\VisitChanged;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Visits\VisitStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The domain Services actually dispatch the right event, with the right
 * actor, at the right point — through BookingService, VisitStatusService and
 * SessionLifecycleService exactly as production traffic would call them
 * (PATIENT_SSE_DOCS.md §7, STAFF_SSE_DOCS.md §7).
 *
 * Event::fake() intercepts before any listener runs, so nothing here touches
 * Redis — that is covered separately by
 * tests/Feature/Realtime/PublishListenerPayloadTest.php.
 */
class DomainEventDispatchTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Mirrors tests/Feature/Booking/PatientBookingTest.php: a Daily-eligible
     * clinic isn't needed here, so every booking test below uses a future
     * (Advance) session, which needs no window configuration and cannot be
     * time-of-day flaky the way a "today" session would be.
     */
    private function openSessionTomorrow(array $overrides = []): SessionVisit
    {
        $clinic = Clinic::factory()->create(['status' => 'active']);

        return SessionVisit::factory()->create(array_merge([
            'clinic_id' => $clinic->id,
            'session_date' => Carbon::today($clinic->timezone)->addDay()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
            'status' => 'open',
            'max_patients' => 8,
            'advance_booking_quota' => 3,
            'consultation_duration_minutes' => 15,
        ], $overrides));
    }

    public function test_patient_booking_dispatches_visit_booked_with_patient_actor(): void
    {
        Event::fake();

        $session = $this->openSessionTomorrow();
        $patient = Patient::factory()->create();

        $visit = app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: $session->id,
            patient: $patient,
            attendeeName: null,
        ));

        Event::assertDispatched(VisitChanged::class, function (VisitChanged $event) use ($visit, $patient) {
            return $event->visit->id === $visit->id
                && $event->changeType === 'booked'
                && $event->actor === ['type' => 'patient', 'id' => $patient->id];
        });
    }

    public function test_staff_booking_dispatches_visit_booked_with_staff_actor(): void
    {
        Event::fake();

        $session = $this->openSessionTomorrow();
        $patient = Patient::factory()->create();
        $staff = ClinicStaff::factory()->create(['clinic_id' => $session->clinic_id]);

        app(BookingService::class)->create(new BookingRequest(
            sessionVisitId: $session->id,
            patient: $patient,
            attendeeName: null,
            bookedByStaff: $staff,
        ));

        Event::assertDispatched(
            VisitChanged::class,
            fn (VisitChanged $event) => $event->actor === ['type' => 'staff', 'id' => $staff->id]
        );
    }

    public function test_staff_status_update_dispatches_visit_status_changed_with_staff_actor(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->called()->create();
        $staff = ClinicStaff::factory()->create();

        Event::fake();

        app(VisitStatusService::class)->updateStatus($visit, 'in_progress', $staff);

        Event::assertDispatched(VisitChanged::class, function (VisitChanged $event) use ($visit, $staff) {
            return $event->visit->id === $visit->id
                && $event->changeType === 'status_changed'
                && $event->actor === ['type' => 'staff', 'id' => $staff->id];
        });
    }

    /**
     * The one asymmetry in the implementation, documented on
     * VisitStatusService::updateStatus(): a caller with no actor to attribute
     * the change to (every real caller is staff-only and always has one)
     * gets a silent skip rather than a fabricated actor id. The transition
     * itself is unaffected.
     */
    public function test_status_update_without_an_actor_transitions_but_publishes_nothing(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->called()->create();

        Event::fake();

        $updated = app(VisitStatusService::class)->updateStatus($visit, 'in_progress');

        $this->assertSame('in_progress', $updated->status);
        Event::assertNotDispatched(VisitChanged::class);
    }

    public function test_patient_cancellation_dispatches_visit_cancelled_with_patient_actor(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $patient = Patient::factory()->create();
        $visit = Visit::factory()->forSession($session)->forPatient($patient)->create();

        Event::fake();

        app(VisitStatusService::class)->cancelByPatient($visit, 'اعتذر المريض', Carbon::now());

        Event::assertDispatched(VisitChanged::class, function (VisitChanged $event) use ($patient) {
            return $event->changeType === 'cancelled' && $event->actor === ['type' => 'patient', 'id' => $patient->id];
        });
    }

    public function test_staff_cancellation_dispatches_visit_cancelled_with_staff_actor(): void
    {
        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->create();
        $staff = ClinicStaff::factory()->create();

        Event::fake();

        app(VisitStatusService::class)->cancelByStaff($visit, $staff, 'سبب إداري', Carbon::now());

        Event::assertDispatched(
            VisitChanged::class,
            fn (VisitChanged $event) => $event->actor === ['type' => 'staff', 'id' => $staff->id]
        );
    }

    public function test_session_start_dispatches_lifecycle_started_exactly_once_even_on_a_repeat_call(): void
    {
        $session = SessionVisit::factory()->onDate(Carbon::yesterday()->toDateString())->create();

        Event::fake();

        $now = CarbonImmutable::now();
        app(SessionLifecycleService::class)->start($session, $now);
        app(SessionLifecycleService::class)->start($session, $now);

        // §7.6's idempotent-replay guarantee extends to the realtime channel:
        // a double-click must not tell every subscriber the session started twice.
        Event::assertDispatchedTimes(SessionLifecycleChanged::class, 1);
    }

    public function test_cancel_day_dispatches_one_lifecycle_event_and_no_per_visit_events(): void
    {
        $session = SessionVisit::factory()->today()->create();

        // A loop, not count(3)->create(): VisitFactory computes queue_number
        // and sort_key from the current DB max at attribute-resolution time,
        // and count()->create() resolves every model's attributes before any
        // of them is persisted, so all three would collide on the same value
        // (see VisitFactory's own class docblock).
        for ($i = 0; $i < 3; $i++) {
            Visit::factory()->forSession($session)->create();
        }

        $staff = ClinicStaff::factory()->create(['clinic_id' => $session->clinic_id]);

        Event::fake();

        app(SessionLifecycleService::class)->cancelDay($session, $staff, 'طارئ');

        Event::assertDispatchedTimes(SessionLifecycleChanged::class, 1);
        Event::assertNotDispatched(VisitChanged::class);
    }
}

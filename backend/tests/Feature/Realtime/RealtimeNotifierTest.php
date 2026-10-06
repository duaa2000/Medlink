<?php

namespace Tests\Feature\Realtime;

use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Realtime\RealtimeNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * RealtimeNotifier's own contract: what it dispatches, and — for the
 * queue-shift diff — when it deliberately dispatches nothing
 * (PATIENT_SSE_DOCS.md §7.2, STAFF_SSE_DOCS.md §7.3).
 */
class RealtimeNotifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_visit_changed_carries_the_given_actor_and_a_computed_expected_time(): void
    {
        Event::fake();

        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->create();

        app(RealtimeNotifier::class)->visitChanged(
            $visit->fresh(['clinicPatient', 'sessionVisit']),
            'status_changed',
            ['type' => 'staff', 'id' => 42],
        );

        Event::assertDispatched(VisitChanged::class, function (VisitChanged $event) use ($visit) {
            return $event->visit->id === $visit->id
                && $event->changeType === 'status_changed'
                && $event->actor === ['type' => 'staff', 'id' => 42]
                && $event->expectedTime !== null;
        });
    }

    public function test_queue_may_have_shifted_is_silent_when_nothing_changed(): void
    {
        Event::fake();

        $session = SessionVisit::factory()->today()->create();
        Visit::factory()->forSession($session)->create();

        $notifier = app(RealtimeNotifier::class);
        $before = $notifier->snapshotExpectedTimes($session->id);

        // Nothing mutated between the two snapshots.
        $notifier->queueMayHaveShifted($session, $before);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }

    public function test_queue_may_have_shifted_reports_every_appointment_whose_time_moved(): void
    {
        Event::fake();

        $session = SessionVisit::factory()->today()->create();
        $visitA = Visit::factory()->forSession($session)->forPatient(Patient::factory()->create())->create();
        $visitB = Visit::factory()->forSession($session)->forPatient(Patient::factory()->create())->create();

        $notifier = app(RealtimeNotifier::class);
        $before = $notifier->snapshotExpectedTimes($session->id);

        // Simulate the delay accrual SessionLifecycleService::start()/resume()
        // actually writes, between the two snapshots. `actual_started_at` must
        // also be set: since the requested-time-delay-isolation change (2026-09-21,
        // §9.1/Decision A of docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md),
        // `accumulated_delay_seconds` is only consulted once a session has
        // actually started — an unstarted session's Expected Time is driven by
        // the live pre-start indicator instead, which a bare column write does
        // not affect. Writing `actual_started_at` here is what makes this an
        // honest simulation of "already started, then delay accrued" rather
        // than a write the resolver would now correctly ignore.
        // Started on time (the start delay is derived from the planned and actual
        // start, Spec §12.3a v9), so the 900 seconds are pure interruption delay and
        // the test does not depend on the real clock.
        $session->actual_started_at = Carbon::parse(
            substr((string) $session->session_date, 0, 10).' '.$session->start_time,
            $session->clinic->timezone ?: config('app.timezone'),
        )->utc();
        $session->accumulated_delay_seconds = 900;
        $session->save();

        $notifier->queueMayHaveShifted($session->fresh(), $before);

        Event::assertDispatched(SessionQueueRecalculated::class, function (SessionQueueRecalculated $event) use ($visitA, $visitB) {
            $visitIds = collect($event->changes)->pluck('visit_id')->all();

            return in_array($visitA->id, $visitIds, true) && in_array($visitB->id, $visitIds, true);
        });
    }

    public function test_queue_may_have_shifted_excludes_the_given_visit_id(): void
    {
        Event::fake();

        $session = SessionVisit::factory()->today()->create();
        $visit = Visit::factory()->forSession($session)->create();

        $notifier = app(RealtimeNotifier::class);
        $before = $notifier->snapshotExpectedTimes($session->id);

        $session->accumulated_delay_seconds = 900;
        $session->save();

        // The only visit in the session is also the one being excluded (as
        // BookingService does for the visit its own VisitChanged already
        // covers), so nothing is left to report.
        $notifier->queueMayHaveShifted($session->fresh(), $before, excludeVisitId: $visit->id);

        Event::assertNotDispatched(SessionQueueRecalculated::class);
    }
}

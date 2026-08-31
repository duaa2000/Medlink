<?php

namespace App\Services\Realtime;

use App\Enums\VisitStatus;
use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Events\VisitChanged;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;

/**
 * The one seam BookingService, VisitStatusService and SessionLifecycleService
 * use to publish onto the SSE events — none of them touches Redis or an Event
 * class directly (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §2).
 *
 * Every method here is called from inside the caller's `DB::afterCommit()`,
 * so nothing is ever published for a mutation that rolled back.
 */
class RealtimeNotifier
{
    /**
     * @param  array{type: 'patient'|'staff', id: int}  $actor
     */
    public function visitChanged(Visit $visit, string $changeType, array $actor): void
    {
        event(new VisitChanged($visit, $changeType, $actor, $this->currentExpectedTime($visit)));
    }

    /**
     * @param  list<int>  $affectedPatientIds  Patients still holding a live
     *                                         appointment at the moment of the transition. Supplied only by callers
     *                                         that end those appointments themselves, since the rows cannot say so
     *                                         afterwards — see SessionLifecycleChanged.
     */
    public function sessionLifecycleChanged(
        SessionVisit $session,
        string $transition,
        array $affectedPatientIds = [],
    ): void {
        event(new SessionLifecycleChanged($session, $transition, $affectedPatientIds));
    }

    /**
     * A read-only, best-effort snapshot of every active appointment's
     * Expected Time in a session, keyed by visit id. Callers take one of
     * these *before* a mutation and pass it to queueMayHaveShifted()
     * afterwards, so only the appointments that actually moved are reported.
     *
     * Best-effort and unlocked on purpose: it only decides *whether* to
     * notify, never a domain outcome. A race against a concurrent write can
     * therefore cause at most a spurious or missed notification — never
     * incorrect data, since every client reconciles against the existing GET
     * endpoints (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §8).
     *
     * @return array<int, array{patient_id: int, expected_time: ?string}>
     */
    public function snapshotExpectedTimes(int $sessionId): array
    {
        return $this->activeExpectedTimesFor($sessionId);
    }

    /**
     * Recomputes Expected Time for the session and dispatches
     * SessionQueueRecalculated for exactly the appointments whose value
     * changed since $before. A no-op when nothing changed — e.g. a session
     * pause, which never touches accumulated delay, never fires an empty
     * event.
     *
     * $excludeVisitId omits the visit already covered by an accompanying
     * VisitChanged dispatch, so the same appointment's Expected Time is never
     * reported twice for one mutation.
     *
     * @param  array<int, array{patient_id: int, expected_time: ?string}>  $before
     */
    public function queueMayHaveShifted(SessionVisit $session, array $before, ?int $excludeVisitId = null): void
    {
        $after = $this->activeExpectedTimesFor((int) $session->id);

        $changes = [];

        foreach ($after as $visitId => $state) {
            if ($visitId === $excludeVisitId) {
                continue;
            }

            $previousExpectedTime = $before[$visitId]['expected_time'] ?? null;

            if ($previousExpectedTime === $state['expected_time']) {
                continue;
            }

            $changes[] = [
                'visit_id' => $visitId,
                'patient_id' => $state['patient_id'],
                'expected_time' => $state['expected_time'],
            ];
        }

        if ($changes === []) {
            return;
        }

        event(new SessionQueueRecalculated($session, $changes));
    }

    /**
     * @return array<int, array{patient_id: int, expected_time: ?string}>
     */
    private function activeExpectedTimesFor(int $sessionId): array
    {
        $resolver = $this->freshExpectedTimeResolver();

        return Visit::query()
            ->where('session_visit_id', $sessionId)
            ->whereIn('status', VisitStatus::nonTerminal())
            ->with(['sessionVisit.clinic', 'clinicPatient'])
            ->get()
            ->filter(fn (Visit $visit) => $visit->clinicPatient !== null)
            ->mapWithKeys(fn (Visit $visit) => [
                (int) $visit->id => [
                    'patient_id' => (int) $visit->clinicPatient->patient_id,
                    'expected_time' => $resolver->forVisit($visit)?->toIso8601String(),
                ],
            ])
            ->all();
    }

    private function currentExpectedTime(Visit $visit): ?string
    {
        return $this->freshExpectedTimeResolver()->forVisit($visit)?->toIso8601String();
    }

    /**
     * A new instance every time, never the container's request-scoped one
     * (App\Providers\AppServiceProvider registers ExpectedTimeResolver as
     * `scoped` specifically so it can memoise a session's ordering across one
     * HTTP request). That memoisation is exactly wrong for a before/after
     * diff computed within the same request: reusing the scoped instance
     * would silently return the *pre-mutation* ordering for the "after" read.
     * ExpectedTimeCalculator and SessionSchedule are both stateless, so
     * constructing fresh is cheap and carries no cache to go stale.
     */
    private function freshExpectedTimeResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver(
            app(ExpectedTimeCalculator::class),
            app(SessionSchedule::class),
        );
    }
}

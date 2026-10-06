<?php

namespace App\Services\Visits;

use App\Enums\VisitStatus;
use App\Exceptions\Booking\CancellationNotAllowedException;
use App\Exceptions\Booking\InvalidStatusTransitionException;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Appointment status transitions and cancellation.
 *
 * Two invariants hold across every operation here, and both are load-bearing:
 *
 *  - No transition renumbers anyone else (Scheduling Spec §3 rule 5, §11). The
 *    one number that does change is the leaving appointment's own: a cancelled
 *    or no-show visit gives up its `queue_number` to the place (§8.3.2, v8 —
 *    enforced by the `Visit` model), and keeps its key as the memory of where
 *    it sat.
 *  - Nothing is pulled forward. Cancelling or marking a no-show leaves its
 *    place holding the time, so it advances nobody (§11, §13).
 *
 * **v7 §12.2a (proposed): this class no longer accumulates ordinary
 * consultation slip.** Before v7, completing a consultation late added the
 * overrun to the session's single `Δ` scalar here (`accumulateSlip()`,
 * removed). Under the cascading recurrence, slip is derived on read directly
 * from `started_at`/`ended_at` (`ExpectedTimeCalculator::cascadingStartTimes()`)
 * — nothing is written at completion time any more. `SessionLifecycleService`
 * still writes `accumulated_delay_seconds` for the two sources §12.2a keeps
 * flat: the frozen pre-start seed (`start()`) and pause/resume interruptions
 * (`resume()`).
 */
class VisitStatusService
{
    public function __construct(
        private readonly SessionLifecycleService $sessions,
        private readonly RealtimeNotifier $realtime,
    ) {}

    /**
     * Reachable statuses, keyed by current status.
     *
     * `called` has no remaining writer. It stays as a *source* only, so a row
     * already in `called` from before this operational-model change can still
     * be examined or marked a no-show/deferred — it is never produced again by
     * any code path (see `ExamineNowService` and `UpdateVisitStatusRequest`,
     * which together are the only ways `in_progress` and `called` are ever
     * reached or would have been reached).
     *
     * `deferred` means "turn passed, patient present and waiting" (Spec §10) —
     * a late patient keeps their number and is never auto-moved or auto-marked a
     * no-show. It can return to in_progress when staff choose to examine them.
     *
     * `in_progress` reaches `no_show` directly: the current-patient card's "Did
     * not attend" action targets whoever is currently being examined, and there
     * is no intermediate status for that.
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'booked' => ['in_progress', 'no_show', 'deferred'],
        'called' => ['in_progress', 'no_show', 'deferred'],
        'in_progress' => ['completed', 'no_show', 'deferred'],
        'deferred' => ['in_progress', 'no_show'],
        'completed' => [],
        'no_show' => [],
        'cancelled' => [],
    ];

    /**
     * `$actor` is optional only for backward compatibility with callers
     * outside the HTTP layer (e.g. tests exercising delay accumulation
     * directly) that have no staff member to attribute the change to. Every
     * real caller is staff-only (STAFF_API_DOCS.md, `PATCH .../visits/{visit}/status`),
     * so a null actor means "cannot attribute this change" and the realtime
     * notification is skipped rather than publishing a fabricated actor id
     * (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §7.1) — the status transition
     * itself is unaffected either way.
     */
    public function updateStatus(Visit $visit, string $status, ?ClinicStaff $actor = null): Visit
    {
        $before = $this->realtime->snapshotExpectedTimes((int) $visit->session_visit_id);

        return DB::transaction(function () use ($visit, $status, $actor, $before) {
            // Locked first, in the same order ExamineNowService uses (session,
            // then visit) — completing the current patient can trigger
            // auto-advance below, which takes the session lock itself; locking
            // it here too keeps every path through this session ordered the same
            // way, so two concurrent operations can never deadlock on the
            // reverse order.
            $session = SessionVisit::query()->lockForUpdate()->findOrFail($visit->session_visit_id);
            $locked = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            $current = $locked->status;

            if (! in_array($status, self::TRANSITIONS[$current] ?? [], true)) {
                throw InvalidStatusTransitionException::between($current, $status);
            }

            // Spec v11 §10: a patient examined out of turn released their place
            // (it may already belong to someone else), so there is nowhere to
            // send them back to wait.
            if ($status === VisitStatus::Deferred->value && $locked->place_released_at !== null) {
                throw InvalidStatusTransitionException::placeReleased($current, $status);
            }

            $locked->update([
                'status' => $status,
                ...$this->timestampsFor($status, $locked),
            ]);

            // v7 §12.2a (proposed): ordinary slip is no longer accumulated
            // here — it is derived on read from started_at/ended_at. See the
            // class docblock.
            if ($status === 'completed') {
                // OPERATIONAL_MODEL_EXAMINE_NOW.md — "End consultation" auto-
                // advances the queue: the room just freed, so the next eligible
                // patient by internal ordering key becomes current automatically.
                // Deliberately not done for `no_show` ("Did not attend") — that
                // only frees the room; staff choose who is next via ExamineNowService.
                $this->sessions->admitNextIfRoomFree($session);
            }

            // A status change is the only thing that can leave a session with
            // nothing left to work, so this is where completion is evaluated.
            // Inside the same transaction, so the appointment write and the
            // session write either both land or neither does.
            $this->sessions->completeIfFinished($session);

            if ($actor !== null) {
                DB::afterCommit(function () use ($locked, $actor, $before) {
                    $fresh = $locked->fresh()->load(['clinicPatient', 'sessionVisit']);

                    $this->realtime->visitChanged($fresh, 'status_changed', ['type' => 'staff', 'id' => (int) $actor->id]);
                    $this->realtime->queueMayHaveShifted($fresh->sessionVisit, $before, excludeVisitId: $fresh->id);
                });
            }

            return $locked->fresh();
        });
    }

    /**
     * Patient-initiated cancellation. Only an appointment still waiting may be
     * cancelled by the patient; once staff have called them it is a clinic
     * decision.
     */
    public function cancelByPatient(Visit $visit, ?string $reason, Carbon $now): Visit
    {
        // No explicit actor: only the owning patient can reach this path
        // (controller/policy enforced), so the actor is resolved from the
        // visit's own clinic-patient record inside cancel().
        return $this->cancel($visit, $reason, $now, allowedFrom: ['booked'], actor: null);
    }

    /**
     * Staff cancellation. The reason is optional; the actor is recorded in the
     * realtime event either way.
     */
    public function cancelByStaff(Visit $visit, ClinicStaff $staff, ?string $reason, Carbon $now): Visit
    {
        return $this->cancel(
            $visit,
            $reason,
            $now,
            allowedFrom: ['booked', 'called', 'deferred', 'no_show'],
            actor: ['type' => 'staff', 'id' => (int) $staff->id],
        );
    }

    /**
     * Whether the cancellation happened on the appointment day itself.
     *
     * Booking Policy §13/§14 and Spec §11: cancelling before the day frees
     * Advance capacity; cancelling on the day does not reopen it, leaving an
     * operational gap staff may fill with a patient who is physically present.
     *
     * Capacity is derived from live counts rather than stored, so no write is
     * needed to express either case — but the distinction is surfaced to the
     * client, which is why it is computed here rather than inferred by the caller.
     */
    public function cancelledOnAppointmentDay(Visit $visit, Carbon $now): bool
    {
        $sessionDate = $visit->sessionVisit?->session_date;

        if ($sessionDate === null) {
            return false;
        }

        return substr((string) $sessionDate, 0, 10) === $now->toDateString();
    }

    /**
     * @param  list<string>  $allowedFrom
     * @param  array{type: 'patient'|'staff', id: int}|null  $actor  Null resolves
     *                                                               to the visit's own patient — see cancelByPatient().
     */
    private function cancel(Visit $visit, ?string $reason, Carbon $now, array $allowedFrom, ?array $actor): Visit
    {
        $before = $this->realtime->snapshotExpectedTimes((int) $visit->session_visit_id);

        return DB::transaction(function () use ($visit, $reason, $allowedFrom, $actor, $before) {
            // The session first, as booking creation and every other writer
            // does (§8, CLAUDE.md §8): vacating a place makes it available to
            // the next booking, so the two must not interleave on the same
            // place. Same lock order as updateStatus() and ExamineNowService.
            SessionVisit::query()->lockForUpdate()->findOrFail($visit->session_visit_id);
            $locked = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            if (! in_array($locked->status, $allowedFrom, true)) {
                throw CancellationNotAllowedException::forStatus($locked->status);
            }

            // A status change, never a soft delete. The row keeps its key, so
            // the place stays in the queue and nobody behind it advances; it
            // gives up its number, which the next occupant of the place takes.
            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
            ]);

            // Cancelling the last outstanding appointment finishes the session
            // just as completing it would.
            $this->sessions->completeIfFinished($locked->sessionVisit);

            DB::afterCommit(function () use ($locked, $actor, $before) {
                $fresh = $locked->fresh()->load(['clinicPatient', 'sessionVisit']);

                $resolvedActor = $actor ?? ['type' => 'patient', 'id' => (int) $fresh->clinicPatient->patient_id];

                $this->realtime->visitChanged($fresh, 'cancelled', $resolvedActor);
                $this->realtime->queueMayHaveShifted($fresh->sessionVisit, $before, excludeVisitId: $fresh->id);
            });

            return $locked->fresh();
        });
    }

    /**
     * @return array<string, Carbon>
     */
    private function timestampsFor(string $status, Visit $visit): array
    {
        return match ($status) {
            'called' => $visit->called_at ? [] : ['called_at' => now()],
            'in_progress' => $visit->started_at ? [] : ['started_at' => now()],
            'completed' => ['ended_at' => now()],
            default => [],
        };
    }
}

<?php

namespace App\Services\Visits;

use App\Enums\VisitStatus;
use App\Exceptions\Booking\InvalidStatusTransitionException;
use App\Exceptions\Visits\CurrentPatientExistsException;
use App\Exceptions\Visits\SessionActivationRequiredException;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Sessions\SessionLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Examine now" — make one waiting appointment the session's current patient.
 *
 * Replaces the removed "call" step (docs/OPERATIONAL_MODEL_EXAMINE_NOW.md):
 * there is no intermediate status, and staff choose who is examined next by
 * calling this on any waiting appointment, in or out of turn.
 *
 * Four things can be true of a request, and each is settled inside the one
 * transaction that holds the session's row lock — the same lock booking
 * creation and session start take, so no booking can claim a place while it is
 * being released:
 *
 *  1. **The session may not be running** (not started, or paused). Staff are
 *     asked to confirm first; confirming starts or resumes it *without*
 *     admitting the first waiting patient (that is what Start and Resume do on
 *     their own), because the patient named here is the one who goes in.
 *  2. **Another patient may be in the room.** At most one appointment per
 *     session is `in_progress`, so staff confirm ending that consultation.
 *  3. **The patient may be going ahead of others** (Scheduling Spec v11 §10):
 *     someone with a smaller internal key is still waiting. Then the patient
 *     gives up their place and number — the place becomes a vacated place that
 *     the next booking can take — and the room is theirs until their
 *     consultation ends, which delays whoever it overlaps (§12.2a). A patient
 *     who is simply next keeps everything, as before.
 *  4. **Nothing else moves.** No other `queue_number` or `sort_key` is
 *     written, and nobody is pulled forward.
 */
class ExamineNowService
{
    public function __construct(
        private readonly SessionLifecycleService $sessions,
        private readonly RealtimeNotifier $realtime,
    ) {}

    public function examine(
        Visit $visit,
        ClinicStaff $actor,
        bool $confirmEndCurrent = false,
        bool $confirmSessionActivation = false,
    ): Visit {
        $before = $this->realtime->snapshotExpectedTimes((int) $visit->session_visit_id);

        return DB::transaction(function () use ($visit, $actor, $confirmEndCurrent, $confirmSessionActivation, $before) {
            $now = CarbonImmutable::now();

            // Session first, then the visit: the order every writer in this
            // domain uses, so two operations on one session cannot deadlock.
            $session = SessionVisit::query()->lockForUpdate()->findOrFail($visit->session_visit_id);
            $target = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            // Eligibility is a visit question and comes before any question
            // about the session, so a finished appointment is always refused
            // as exactly that.
            if (! in_array($target->status, VisitStatus::waiting(), true)) {
                throw InvalidStatusTransitionException::between($target->status, VisitStatus::InProgress->value);
            }

            $current = $this->currentPatientOf($session, $target);
            $activation = $this->sessions->activationNeeded($session, $now);

            if ($activation !== null && ! $confirmSessionActivation) {
                throw SessionActivationRequiredException::for(
                    $activation,
                    $target,
                    $current,
                    $this->sessions->plannedStartOf($session)->toIso8601String(),
                );
            }

            if ($current !== null && ! $confirmEndCurrent) {
                throw CurrentPatientExistsException::between($current, $target);
            }

            if ($activation !== null) {
                $this->sessions->activate($session, $activation, $now);
            }

            $endedCurrent = $current === null ? null : $this->endConsultation($current, $now);

            $this->enterRoom($target, $now);

            DB::afterCommit(function () use ($target, $endedCurrent, $actor, $before, $session) {
                $freshTarget = $target->fresh()->load(['clinicPatient', 'sessionVisit']);
                $this->realtime->visitChanged($freshTarget, 'status_changed', ['type' => 'staff', 'id' => (int) $actor->id]);

                if ($endedCurrent !== null) {
                    $freshEnded = $endedCurrent->fresh()->load(['clinicPatient', 'sessionVisit']);
                    $this->realtime->visitChanged($freshEnded, 'status_changed', ['type' => 'staff', 'id' => (int) $actor->id]);
                }

                // The session as it stands after commit: starting or resuming
                // it changed the delay the listeners read from it.
                $this->realtime->queueMayHaveShifted($session->fresh(), $before, excludeVisitId: $target->id);
            });

            return $target->fresh();
        });
    }

    private function currentPatientOf(SessionVisit $session, Visit $target): ?Visit
    {
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', VisitStatus::InProgress->value)
            ->where('id', '!=', $target->id)
            ->with('clinicPatient.patient')
            ->lockForUpdate()
            ->first();
    }

    private function endConsultation(Visit $current, CarbonImmutable $now): Visit
    {
        $current->update(['status' => VisitStatus::Completed->value, 'ended_at' => $now]);

        return $current->fresh();
    }

    /**
     * The patient becomes the current one. Going ahead of anyone releases their
     * place in the same save, and the `Visit` model clears `queue_number` with
     * it — the place keeps its `sort_key` as the memory of where it sat.
     */
    private function enterRoom(Visit $target, CarbonImmutable $now): void
    {
        if ($this->goesAheadOfAnyoneWaiting($target)) {
            // Assigned directly, not mass-filled: the column is deliberately
            // not fillable, so no request body can ever release a place.
            $target->place_released_at = $now;
        }

        $target->fill([
            'status' => VisitStatus::InProgress->value,
            'started_at' => $target->started_at ?? $now,
        ]);

        $target->save();
    }

    /**
     * Whether any appointment still waiting sits ahead of this one in the
     * internal order. Judged on the key alone — never on `queue_number` or
     * Expected Time, which are not ordering authorities (Spec §12.7).
     */
    private function goesAheadOfAnyoneWaiting(Visit $target): bool
    {
        if ($target->sort_key === null) {
            return false;
        }

        return Visit::query()
            ->where('session_visit_id', $target->session_visit_id)
            ->whereIn('status', VisitStatus::waiting())
            ->where('sort_key', '<', $target->sort_key)
            ->exists();
    }
}

<?php

namespace App\Services\Sessions;

use App\Enums\SessionActivation;
use App\Enums\VisitStatus;
use App\Exceptions\Booking\SessionNotActiveException;
use App\Exceptions\Booking\SessionStartedTooEarlyException;
use App\Models\ClinicStaff;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Realtime\RealtimeNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Session operational state.
 *
 * Three things this service does NOT do, and must never start doing:
 *
 *  - **It never completes a session on a clock.** Scheduling Spec §15: the
 *    planned end is a reference, never a deadline. A session runs until its
 *    appointments are done, however long that takes, and no warning is raised
 *    for passing `end_time`.
 *  - **It never completes a session by staff request.** Completion is derived
 *    from appointment state, not asserted by a person — see completeIfFinished().
 *  - **It never touches a queue number, an internal ordering key, or an Expected
 *    Time directly.** Pausing and resuming change the session's status and
 *    record the pause/resume timestamps (Spec §14.2), and resuming adds the
 *    measured interruption to the session's accumulated delay `Δ` (§12.3).
 *    Expected Time itself is derived from `Δ` when it is read, never stored
 *    here — no appointment's time is written by this service.
 */
class SessionLifecycleService
{
    public function __construct(
        private readonly SessionSchedule $schedule,
        private readonly SessionDelayService $delay,
        private readonly RealtimeNotifier $realtime,
    ) {}

    /**
     * Scheduling Spec §7.6 — the explicit staff action that begins examinations.
     *
     * This exists because the clock is not evidence. A session's planned start
     * is a plan; until a person confirms the doctor is seeing patients, telling
     * patients otherwise is simply false, and a patient who travels to the
     * clinic on that signal has been misled.
     *
     * **Idempotent as a state transition**, independently of any
     * `Idempotency-Key`: a call against an already-started session returns the
     * existing state and never rewrites `actual_started_at`. So a double-click,
     * a retry on a flaky connection, and two staff pressing at once are all
     * safe. The check comes before the too-early check deliberately — a repeat
     * must never turn into an error.
     *
     * **Records when, never who.** §19 requires no audit trail for this action
     * and §20.2 F3 forbids an actor column, so none is written.
     *
     * It assigns no queue number, changes none, reorders nobody and re-keys
     * nobody. Its only effect beyond `actual_started_at` is to freeze the
     * accrued pre-start delay (§12.3a).
     */
    public function start(SessionVisit $session, ?CarbonImmutable $now = null): SessionVisit
    {
        $now ??= CarbonImmutable::now();

        // STAFF_SSE_DOCS.md §7.3 — taken before the lock so a genuine start
        // (never an idempotent replay, which returns early below without
        // touching Redis at all) can report which appointments' Expected Time
        // moved once the freshly-frozen delay is applied.
        $before = $this->realtime->snapshotExpectedTimes((int) $session->id);

        return DB::transaction(function () use ($session, $now, $before) {
            // Locked first, so two simultaneous requests produce one write and
            // the loser observes the winner's value rather than overwriting it.
            $locked = SessionVisit::query()->lockForUpdate()->findOrFail($session->id);

            if ($locked->actual_started_at !== null) {
                return $locked;
            }

            $this->markStarted($locked, $now);

            // OPERATIONAL_MODEL_EXAMINE_NOW.md — the queue advances itself on
            // start: the first eligible waiting patient by internal ordering
            // key becomes the current patient, with no separate staff action.
            $this->admitNextEligibleVisit($locked);

            DB::afterCommit(function () use ($locked, $before) {
                $fresh = $locked->fresh();

                $this->realtime->sessionLifecycleChanged($fresh, 'started');
                $this->realtime->queueMayHaveShifted($fresh, $before);
            });

            return $locked->fresh();
        });
    }

    /**
     * What it would take for this session to be running, or null when it
     * already is — the question "Examine now" asks before it does anything.
     *
     * Reads state only. It throws when the session cannot be brought to the
     * running state at all, so a confirmation is never offered for something
     * that would then be refused:
     *
     *  - a closed day (`completed` / `cancelled`) has nothing left to run;
     *  - an unstarted session cannot start before its planned start (§7.6) —
     *    that rule is absolute, and examining a patient does not relax it;
     *  - a session paused before it was ever started has no running state to
     *    return to, and starting it from `paused` is not a transition that
     *    exists; it must be resumed through the ordinary controls first.
     *
     * The caller holds the session's row lock.
     */
    public function activationNeeded(SessionVisit $session, ?CarbonImmutable $now = null): ?SessionActivation
    {
        $now ??= CarbonImmutable::now();

        if ($session->status === 'paused') {
            if ($session->actual_started_at === null) {
                throw SessionNotActiveException::forStatus($session->status, 'examine');
            }

            return SessionActivation::Resume;
        }

        if ($session->status !== 'open') {
            throw SessionNotActiveException::forStatus($session->status, 'examine');
        }

        if ($session->actual_started_at !== null) {
            return null;
        }

        $plannedStart = $this->plannedStartOf($session);

        if ($now->lessThan($plannedStart)) {
            throw SessionStartedTooEarlyException::before($plannedStart->toIso8601String());
        }

        return SessionActivation::Start;
    }

    /**
     * Bring the session to the running state **without admitting anyone**.
     *
     * `start()` and `resume()` each end by admitting the first waiting patient,
     * which is right when staff press Start or Resume. Here the caller already
     * knows who goes in next — the patient staff asked to examine — so admitting
     * someone else first would put the wrong person in the room. The state
     * transition is the same one those methods make; only the admission is
     * left out.
     *
     * The caller holds the session's row lock and runs inside its transaction.
     */
    public function activate(SessionVisit $session, SessionActivation $activation, CarbonImmutable $now): void
    {
        match ($activation) {
            SessionActivation::Start => $this->markStarted($session, $now),
            SessionActivation::Resume => $this->markResumed($session),
        };

        DB::afterCommit(fn () => $this->realtime->sessionLifecycleChanged(
            $session->fresh(),
            $activation === SessionActivation::Start ? 'started' : 'resumed',
        ));
    }

    /**
     * The state change of Start: record the moment and freeze the pre-start
     * delay (§7.6, §12.3a). Shared by `start()` and `activate()`.
     */
    private function markStarted(SessionVisit $locked, CarbonImmutable $now): void
    {
        if (! in_array($locked->status, self::STARTABLE_FROM, true)) {
            throw SessionNotActiveException::forStatus($locked->status, 'start');
        }

        $plannedStart = $this->plannedStartOf($locked);

        if ($now->lessThan($plannedStart)) {
            throw SessionStartedTooEarlyException::before($plannedStart->toIso8601String());
        }

        // Assigned directly rather than through update(): neither column is
        // mass-assignable, precisely so no request body can ever set them,
        // and update() would silently discard both.
        $locked->actual_started_at = $now;
        $locked->accumulated_delay_seconds = $this->delay->frozenDelaySeconds($plannedStart, $now);
        $locked->save();
    }

    /**
     * The session's planned start in the clinic's timezone — what the Start
     * rule (§7.6) is measured against, and what a confirmation shows.
     */
    public function plannedStartOf(SessionVisit $session): CarbonImmutable
    {
        return $this->schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $session->clinic?->timezone,
        );
    }

    /**
     * Scheduling Spec §12.3 — add to the session's accumulated delay `Δ`.
     *
     * The single writer of `accumulated_delay_seconds` after session start, and
     * the only place the monotonicity the whole design rests on can be broken.
     * It therefore refuses to move the value downwards: a non-positive amount is
     * a no-op rather than a subtraction, so an early consultation or a
     * mis-signed calculation cannot pull published times earlier (§12.6).
     *
     * Locked, because two appointments completing at once would otherwise read
     * the same `Δ` and one increment would be lost.
     */
    public function accumulateDelay(SessionVisit $session, int $seconds): SessionVisit
    {
        if ($seconds <= 0) {
            return $session;
        }

        return DB::transaction(function () use ($session, $seconds) {
            $locked = SessionVisit::query()->lockForUpdate()->findOrFail($session->id);

            // Direct assignment, not update(): the column is deliberately not
            // mass-assignable so no request body can ever reach it.
            $locked->accumulated_delay_seconds = (int) $locked->accumulated_delay_seconds + $seconds;
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Only an `open` session can be started (Spec §7.6 precondition 2). A
     * `completed` or `cancelled` day has nothing left to begin.
     *
     * @var list<string>
     */
    private const STARTABLE_FROM = ['open'];

    /**
     * Session states from which automatic completion is possible.
     *
     * A paused session is included: if the last patient is finished while intake
     * is paused, the day is still over. `completed` and `cancelled` are already
     * terminal for the session.
     *
     * @var list<string>
     */
    private const COMPLETABLE_FROM = ['open', 'paused'];

    /**
     * Scheduling Spec §14.2 — an interruption's duration is computed
     * automatically, as the elapsed time between this call and the matching
     * `resume()`, never entered manually by staff.
     *
     * Recorded as a `session_adjustments` row (`action='pause'`) using its
     * existing `occurred_at` column for the pause moment — no new duration
     * column is needed. `resume()` locates this row and fills its existing
     * `resolved_at` column; the two together give the duration
     * (`SessionAdjustment::interruptionDurationInSeconds()`).
     */
    public function pause(SessionVisit $session): SessionVisit
    {
        return DB::transaction(function () use ($session) {
            $locked = $this->transition($session, from: ['open'], to: 'paused', action: 'pause');

            SessionAdjustment::query()->create([
                'session_visit_id' => $locked->id,
                'action' => 'pause',
                'occurred_at' => now(),
            ]);

            // No queue-shift diff here: a pause never touches accumulated
            // delay (only resume() does, via accumulateDelay()), so Expected
            // Time cannot have moved.
            DB::afterCommit(fn () => $this->realtime->sessionLifecycleChanged($locked->fresh(), 'paused'));

            return $locked;
        });
    }

    /**
     * Resolves the session's currently open pause adjustment (if any) by
     * setting its `resolved_at`, so the interruption contributes to
     * accumulated delay exactly once (Spec §12.3, §14.2) — never again after
     * this point, and never before it either.
     */
    public function resume(SessionVisit $session): SessionVisit
    {
        // Taken before the lock, mirroring start() — resume can add to
        // accumulated delay below and shift Expected Time for the session's
        // active appointments (STAFF_SSE_DOCS.md §7.3).
        $before = $this->realtime->snapshotExpectedTimes((int) $session->id);

        return DB::transaction(function () use ($session, $before) {
            $locked = $this->transition($session, from: ['paused'], to: 'open', action: 'resume');

            // Same auto-advance as start(): resuming intake admits the next
            // eligible patient if the room is free.
            $this->admitNextEligibleVisit($locked);

            $resumed = $this->closeOpenInterruption($locked);

            if ($resumed === null) {
                DB::afterCommit(fn () => $this->realtime->sessionLifecycleChanged($locked->fresh(), 'resumed'));

                return $locked;
            }

            DB::afterCommit(function () use ($resumed, $before) {
                $fresh = $resumed->fresh();

                $this->realtime->sessionLifecycleChanged($fresh, 'resumed');
                $this->realtime->queueMayHaveShifted($fresh, $before);
            });

            return $resumed;
        });
    }

    /**
     * The state change of Resume: back to `open`, and the interruption that
     * just ended is added to the session's delay. Shared by `resume()` (which
     * then admits the next patient) and `activate()` (which does not).
     */
    private function markResumed(SessionVisit $session): SessionVisit
    {
        $locked = $this->transition($session, from: ['paused'], to: 'open', action: 'resume');

        return $this->closeOpenInterruption($locked) ?? $locked;
    }

    /**
     * Resolves the session's currently open pause adjustment (if any) by
     * setting its `resolved_at`, so the interruption contributes to
     * accumulated delay exactly once (Spec §12.3, §14.2) — never again after
     * this point, and never before it either.
     *
     * Null when no pause was open: nothing was added.
     */
    private function closeOpenInterruption(SessionVisit $locked): ?SessionVisit
    {
        $openPause = SessionAdjustment::query()
            ->where('session_visit_id', $locked->id)
            ->where('action', 'pause')
            ->whereNull('resolved_at')
            ->lockForUpdate()
            ->latest('occurred_at')
            ->first();

        if ($openPause === null) {
            return null;
        }

        $resumedAt = CarbonImmutable::now();
        $openPause->update(['resolved_at' => $resumedAt]);

        // Spec §14.2: applied at the moment the interruption is recorded as
        // complete, and exactly once. Resolving the row first is what makes
        // that true — a second resume finds no open pause and adds nothing.
        return $this->accumulateDelay($locked, $this->delay->interruptionSeconds(
            CarbonImmutable::parse($openPause->occurred_at),
            $resumedAt,
        ));
    }

    /**
     * Complete the session if, and only if, no appointment still needs working
     * **and** the planned end has passed.
     *
     * This is the **only** path to `completed`. There is no manual completion:
     * a session is finished when its appointments say so, which removes the
     * possibility of a staff member closing a day while a patient is still
     * waiting — including a `deferred` patient sitting in the waiting room.
     *
     * Conditions, all required:
     *   - the session is `open` or `paused`;
     *   - it has at least one appointment (an empty session has nothing to
     *     finish, and completing it would be meaningless);
     *   - none of its appointments is in a non-terminal state;
     *   - **`now >= session.end_time`** *(Amended — Scheduling Spec §15/invariant
     *     4: early completion now additionally requires the planned end to have
     *     passed. The other direction is unchanged — a session with outstanding
     *     work still never auto-closes or warns merely for running past its
     *     planned end.)*
     *
     * **Two trigger paths feed this one derivation.** The ordinary case — the
     * last appointment turns terminal after the planned end has already passed
     * — is still caught by the existing mutation-triggered calls below, in the
     * same transaction as the triggering write. The case this amendment adds a
     * trigger for — every appointment already terminal *before* the planned
     * end arrives — has no appointment write left to hang a re-check on once
     * the clock catches up, so `sessions:complete-finished` (see
     * `routes/console.php`) sweeps `open` sessions every minute and calls this
     * same method, which is a no-op for anything not actually eligible.
     *
     * Race safety: the caller runs this inside its own transaction, and the
     * session row is locked before the count is taken. Two staff members
     * finishing the last two appointments concurrently therefore serialise —
     * the second sees the first's write and exactly one completion occurs.
     *
     * Returns true when this call completed the session.
     */
    public function completeIfFinished(SessionVisit $session, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($session, $now) {
            $locked = SessionVisit::query()->lockForUpdate()->find($session->id);

            if ($locked === null || ! in_array($locked->status, self::COMPLETABLE_FROM, true)) {
                return false;
            }

            // Two plain counts rather than one conditional aggregate: both run
            // inside the lock, so the extra query costs nothing in correctness
            // and the intent stays readable. Soft-deleted rows are excluded by
            // the model's global scope.
            $appointments = Visit::query()->where('session_visit_id', $locked->id);

            $total = (clone $appointments)->count();
            $pending = (clone $appointments)->whereIn('status', VisitStatus::nonTerminal())->count();

            if ($total === 0 || $pending > 0) {
                return false;
            }

            // New condition (§15, amended): work being done is necessary but no
            // longer sufficient — the planned end must also have passed.
            // Compared in the clinic's own timezone, consistent with every
            // other planned-time comparison in this domain (Spec §1).
            $plannedEnd = $this->schedule->plannedEndAt(
                (string) $locked->session_date,
                (string) $locked->end_time,
                $locked->clinic?->timezone,
            );

            if ($now->lessThan($plannedEnd)) {
                return false;
            }

            $locked->update(['status' => 'completed']);

            // No queue-shift diff: completion requires zero non-terminal
            // appointments left in the session (`$pending === 0` above), so
            // there is nothing left an Expected Time could be published for.
            DB::afterCommit(fn () => $this->realtime->sessionLifecycleChanged($locked->fresh(), 'completed'));

            return true;
        });
    }

    /**
     * The doctor cannot work today: record the adjustment and cancel the day's
     * appointments.
     *
     * Patients are not moved anywhere. Moving them is postponement — a
     * separate operation with its own service and endpoint
     * (PostponementService, STAFF_API_DOCS.md §7.7).
     *
     * @return array{session: SessionVisit, adjustment: SessionAdjustment, cancelled_visits_count: int}
     */
    public function cancelDay(SessionVisit $session, ClinicStaff $staff, string $reason): array
    {
        return DB::transaction(function () use ($session, $reason) {
            $locked = SessionVisit::query()->lockForUpdate()->findOrFail($session->id);

            if (in_array($locked->status, ['cancelled', 'completed'], true)) {
                throw SessionNotActiveException::forStatus($locked->status, 'cancel_day');
            }

            $adjustment = SessionAdjustment::query()->create([
                'session_visit_id' => $locked->id,
                'action' => 'cancel_day',
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            // Read before the update, because after it these rows are
            // indistinguishable from appointments the patients had cancelled
            // themselves — and the urgent notice owes an answer to exactly the
            // people whose day this just ended (NOTIFICATION_SYSTEM_PLAN.md §2.3).
            $strandedPatientIds = $locked->visits()
                ->whereIn('status', VisitStatus::nonTerminal())
                ->with('clinicPatient')
                ->get()
                ->map(fn ($visit) => $visit->clinicPatient?->patient_id)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            // Cancellation is a status change, never a delete: each row keeps its
            // key and nobody is renumbered (Spec §11). A cancelled row holds no
            // number (§8.3.2). The Visit model releases it on every save, but a
            // query-level update bypasses model events, so it is released here.
            $cancelled = $locked->visits()
                ->whereIn('status', VisitStatus::nonTerminal())
                ->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => $reason,
                    'queue_number' => null,
                ]);

            $locked->update(['status' => 'cancelled']);

            // One coarse event, not one visit.changed per cancelled
            // appointment (STAFF_SSE_DOCS.md §7.2): the client is told to
            // refetch the session's visit list rather than being sent a
            // potentially large burst of individual events.
            DB::afterCommit(fn () => $this->realtime->sessionLifecycleChanged(
                $locked->fresh(),
                'cancelled',
                $strandedPatientIds,
            ));

            return [
                'session' => $locked->fresh(),
                'adjustment' => $adjustment,
                'cancelled_visits_count' => $cancelled,
            ];
        });
    }

    /**
     * OPERATIONAL_MODEL_EXAMINE_NOW.md — the queue advances itself whenever
     * the consultation room becomes free: session start, session resume, or
     * (via VisitStatusService::updateStatus()) a consultation being completed.
     * Deliberately **not** called after a "Did not attend" (`no_show`): that
     * only frees the room, and the current-patient slot stays empty until
     * staff explicitly choose who is next via "Examine now" — an out-of-order
     * choice a no_show is more likely to prompt than an ordinary completion.
     *
     * Admits the next `booked`/`deferred`/(legacy)`called` visit by internal
     * ordering key (`sort_key`) — the same eligibility `examineNow()` allows,
     * since this is the same transition (something in the queue becomes the
     * current patient), just staff-chosen there and automatic here. Changes no
     * `queue_number`, no `sort_key`, and nobody else's status.
     *
     * Self-locking: takes the session's row lock itself, so a caller that does
     * not already hold it (VisitStatusService) can call this directly. A
     * caller that already holds the lock in the same transaction (start(),
     * resume()) re-acquires the same lock harmlessly rather than deadlocking
     * against itself.
     */
    public function admitNextIfRoomFree(SessionVisit $session): ?Visit
    {
        return DB::transaction(function () use ($session) {
            $locked = SessionVisit::query()->lockForUpdate()->findOrFail($session->id);

            return $this->admitNextEligibleVisit($locked);
        });
    }

    private function admitNextEligibleVisit(SessionVisit $session): ?Visit
    {
        $roomOccupied = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', 'in_progress')
            ->exists();

        if ($roomOccupied) {
            return null;
        }

        $next = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereIn('status', VisitStatus::waiting())
            ->whereNotNull('sort_key')
            ->orderBy('sort_key')
            ->lockForUpdate()
            ->first();

        if ($next === null) {
            return null;
        }

        $next->update([
            'status' => 'in_progress',
            'started_at' => $next->started_at ?? now(),
        ]);

        return $next->fresh();
    }

    /**
     * @param  list<string>  $from
     */
    private function transition(SessionVisit $session, array $from, string $to, string $action): SessionVisit
    {
        return DB::transaction(function () use ($session, $from, $to, $action) {
            // Locked so two devices pressing the same button produce one
            // transition rather than two.
            $locked = SessionVisit::query()->lockForUpdate()->findOrFail($session->id);

            if (! in_array($locked->status, $from, true)) {
                throw SessionNotActiveException::forStatus($locked->status, $action);
            }

            $locked->update(['status' => $to]);

            return $locked->fresh();
        });
    }
}

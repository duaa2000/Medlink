<?php

namespace App\Services\Sessions;

use App\Enums\VisitStatus;
use App\Exceptions\Booking\SessionNotActiveException;
use App\Models\ClinicStaff;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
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
 *    Time.** Pausing and resuming change one column on one row.
 */
class SessionLifecycleService
{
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

    public function pause(SessionVisit $session): SessionVisit
    {
        return $this->transition($session, from: ['open'], to: 'paused', action: 'pause');
    }

    public function resume(SessionVisit $session): SessionVisit
    {
        return $this->transition($session, from: ['paused'], to: 'open', action: 'resume');
    }

    /**
     * Complete the session if, and only if, no appointment still needs working.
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
     *   - none of its appointments is in a non-terminal state.
     *
     * Race safety: the caller runs this inside its own transaction, and the
     * session row is locked before the count is taken. Two staff members
     * finishing the last two appointments concurrently therefore serialise —
     * the second sees the first's write and exactly one completion occurs.
     *
     * Returns true when this call completed the session.
     */
    public function completeIfFinished(SessionVisit $session): bool
    {
        return DB::transaction(function () use ($session) {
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

            $locked->update(['status' => 'completed']);

            return true;
        });
    }

    /**
     * The doctor cannot work today: record the adjustment and cancel the day's
     * appointments.
     *
     * Patients are not moved anywhere. Moving them is postponement, which needs
     * the delay-propagation rules (Spec §12) and the internal ordering key
     * (§8.2, UNRESOLVED) and is therefore deferred.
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

            // Cancellation is a status change, never a delete: each row keeps its
            // queue number so nobody is renumbered (Spec §11).
            $cancelled = $locked->visits()
                ->whereIn('status', VisitStatus::nonTerminal())
                ->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => $reason,
                ]);

            $locked->update(['status' => 'cancelled']);

            return [
                'session' => $locked->fresh(),
                'adjustment' => $adjustment,
                'cancelled_visits_count' => $cancelled,
            ];
        });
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

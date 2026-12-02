<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Enums\VisitDeletionScope;
use App\Enums\VisitStatus;
use App\Exceptions\Deletion\DeletionRefusedException;
use App\Models\AdjustmentAffectedVisit;
use App\Models\Notification;
use App\Models\SessionVisit;
use App\Models\User;
use App\Models\Visit;
use App\Services\Realtime\RealtimeNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin deletion of appointments (Scheduling Spec §11b).
 *
 * An appointment of a **finished** session (`completed` / `cancelled`) is plain
 * data: removing it changes nothing anyone is waiting on. An appointment of a
 * **live** session (`open` / `paused`) holds a place in the queue, and removing
 * it removes the place — a gap insertion that pushed everyone behind it later
 * simply vanishes. That is the one deliberate exception to the never-earlier
 * rule, available to the admin alone and only when the scope says `All`. It is a
 * data removal, not a cancellation: nothing is renumbered or re-keyed, and the
 * Expected Time of those behind is merely recomputed on the next read, so the
 * clients are told through the same queue-recalculated event as any other shift.
 *
 * An appointment whose patient is in the room (`in_progress`) is never deleted:
 * removing it would drop the room-busy floor in the middle of a consultation.
 *
 * Locks follow the project order — the session rows first, in ascending id so two
 * deletions cannot deadlock each other, then the appointments — which is also the
 * order booking, status changes and postponement take.
 */
class VisitDeletionService
{
    /** Largest selection one bulk deletion accepts. */
    public const MAX_BULK = 200;

    private const LIVE_SESSION_STATUSES = ['open', 'paused'];

    public function __construct(
        private readonly DeletionLog $log,
        private readonly RealtimeNotifier $realtime,
    ) {}

    /**
     * A single appointment: the admin's confirmation is the choice, so the
     * live-queue exception applies.
     */
    public function delete(Visit $visit, DeletionMode $mode, User $actor): VisitDeletionResult
    {
        return $this->deleteMany([$visit->id], VisitDeletionScope::All, $mode, $actor);
    }

    /**
     * @param  list<int|string>  $visitIds
     *
     * @throws DeletionRefusedException when nothing could be deleted, or the selection is empty or too large
     */
    public function deleteMany(array $visitIds, VisitDeletionScope $scope, DeletionMode $mode, User $actor): VisitDeletionResult
    {
        $ids = array_values(array_unique(array_map('intval', $visitIds)));

        if ($ids === []) {
            throw new DeletionRefusedException('Select at least one appointment.');
        }

        if (count($ids) > self::MAX_BULK) {
            throw new DeletionRefusedException(sprintf('Select at most %d appointments at a time.', self::MAX_BULK));
        }

        // Taken before the transaction, as RealtimeNotifier documents: it only
        // decides what to announce, never a domain outcome.
        $before = $scope->includesLiveSessions() ? $this->snapshotLiveSessions($ids) : [];

        $result = DB::transaction(fn (): VisitDeletionResult => $this->removeWithinTransaction($ids, $scope, $mode, $actor, $before), 3);

        if ($result->deleted === 0 && $result->kept() > 0) {
            throw new DeletionRefusedException($result->summary());
        }

        return $result;
    }

    /**
     * What deleting these appointments would do, before the admin confirms.
     *
     * @param  list<int|string>  $visitIds
     */
    public function impactOfMany(array $visitIds): DeletionImpact
    {
        if (count($visitIds) > self::MAX_BULK) {
            return new DeletionImpact([], [sprintf('More than %d appointments are selected. Nothing will be deleted: narrow the selection.', self::MAX_BULK)]);
        }

        $buckets = $this->buckets($visitIds);

        return new DeletionImpact(
            array_filter([
                'Appointments in finished sessions' => $buckets['finished'],
                'Appointments in live sessions' => $buckets['live'],
                'Patients in the room (never deleted)' => $buckets['inRoom'],
            ]),
            $buckets['live'] > 0
                ? ['Appointments in live sessions are deleted only if you choose "All appointments". Their place in the queue disappears, so patients behind them may be shown earlier times.']
                : [],
        );
    }

    public function impactOf(Visit $visit): DeletionImpact
    {
        $buckets = $this->buckets([$visit->id]);

        return new DeletionImpact(
            ['Appointment' => 1],
            match (true) {
                $buckets['inRoom'] > 0 => ['The patient is in the room, so this appointment cannot be deleted.'],
                $buckets['live'] > 0 => ['This appointment is in a live queue. Its place disappears, so patients behind it may be shown earlier times.'],
                default => [],
            },
        );
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<int, array{patient_id: int, expected_time: ?string}>>  $before
     */
    private function removeWithinTransaction(array $ids, VisitDeletionScope $scope, DeletionMode $mode, User $actor, array $before): VisitDeletionResult
    {
        $sessions = $this->lockSessions($ids);
        $visits = Visit::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        $deletable = [];
        $liveSessionIds = [];
        $keptOpen = 0;
        $keptInRoom = 0;

        foreach ($visits as $visit) {
            $session = $sessions->get($visit->session_visit_id);

            // Its session is already gone: nothing of it is left to delete.
            if ($session === null) {
                continue;
            }

            if ($visit->status === VisitStatus::InProgress->value) {
                $keptInRoom++;

                continue;
            }

            $isLive = in_array($session->status, self::LIVE_SESSION_STATUSES, true);

            if ($isLive && ! $scope->includesLiveSessions()) {
                $keptOpen++;

                continue;
            }

            $deletable[] = $visit->id;

            if ($isLive) {
                $liveSessionIds[$session->id] = $session->id;
            }
        }

        $deletedInLive = $visits->whereIn('id', $deletable)
            ->filter(fn (Visit $visit): bool => isset($liveSessionIds[$visit->session_visit_id]))
            ->count();

        $result = new VisitDeletionResult(count($deletable), $deletedInLive, $keptOpen, $keptInRoom);

        if ($deletable === []) {
            return $result;
        }

        $this->remove($deletable, $mode);
        $this->announce(array_values($liveSessionIds), $before);

        $this->log->record('visit', count($ids) === 1 ? $ids[0] : null, $mode, $actor, [
            'deleted' => $result->deleted,
            'deleted_in_live_sessions' => $result->deletedInLiveSessions,
            'kept' => $result->kept(),
        ]);

        return $result;
    }

    /**
     * Leaf first: the postponement records that name the appointment, then the
     * appointment. A permanent deletion also clears the notification ledger's
     * reference explicitly — the schema would null it, but the outcome should not
     * depend on a foreign-key action.
     *
     * @param  list<int>  $visitIds
     */
    private function remove(array $visitIds, DeletionMode $mode): void
    {
        $pass = DeletionPass::begin($mode);

        $pass->remove(AdjustmentAffectedVisit::query()->whereIn('visit_id', $visitIds));

        if ($mode->isPermanent()) {
            Notification::query()->withTrashed()
                ->whereIn('visit_id', $visitIds)
                ->update(['visit_id' => null]);
        }

        $pass->remove(Visit::query()->whereIn('id', $visitIds));
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, SessionVisit> keyed by id
     */
    private function lockSessions(array $ids): Collection
    {
        $sessionIds = Visit::query()->whereIn('id', $ids)->distinct()->pluck('session_visit_id')->sort()->values();

        return SessionVisit::query()
            ->whereIn('id', $sessionIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Tells the staff and patient screens of every live session whose queue
     * lost a place. The diff is the existing one: only appointments whose
     * Expected Time actually changed are reported, earlier or later.
     *
     * @param  list<int>  $sessionIds
     * @param  array<int, array<int, array{patient_id: int, expected_time: ?string}>>  $before
     */
    private function announce(array $sessionIds, array $before): void
    {
        if ($sessionIds === []) {
            return;
        }

        DB::afterCommit(function () use ($sessionIds, $before): void {
            foreach ($sessionIds as $sessionId) {
                $session = SessionVisit::query()->find($sessionId);

                if ($session !== null) {
                    $this->realtime->queueMayHaveShifted($session, $before[$sessionId] ?? []);
                }
            }
        });
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<int, array{patient_id: int, expected_time: ?string}>>
     */
    private function snapshotLiveSessions(array $ids): array
    {
        $sessionIds = Visit::query()->whereIn('id', $ids)->distinct()->pluck('session_visit_id');

        return SessionVisit::query()
            ->whereIn('id', $sessionIds)
            ->whereIn('status', self::LIVE_SESSION_STATUSES)
            ->pluck('id')
            ->mapWithKeys(fn (int $sessionId): array => [$sessionId => $this->realtime->snapshotExpectedTimes($sessionId)])
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return array{finished: int, live: int, inRoom: int}
     */
    private function buckets(array $ids): array
    {
        $visits = Visit::query()->whereIn('id', $ids)->get(['id', 'status', 'session_visit_id']);
        $sessionStatuses = SessionVisit::query()
            ->whereIn('id', $visits->pluck('session_visit_id')->unique())
            ->pluck('status', 'id');

        $buckets = ['finished' => 0, 'live' => 0, 'inRoom' => 0];

        foreach ($visits as $visit) {
            $sessionStatus = $sessionStatuses->get($visit->session_visit_id);

            if ($sessionStatus === null) {
                continue;
            }

            if ($visit->status === VisitStatus::InProgress->value) {
                $buckets['inRoom']++;
            } elseif (in_array($sessionStatus, self::LIVE_SESSION_STATUSES, true)) {
                $buckets['live']++;
            } else {
                $buckets['finished']++;
            }
        }

        return $buckets;
    }
}

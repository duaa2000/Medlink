<?php

namespace App\Console\Commands\Sessions;

use App\Events\SessionDelayTicked;
use App\Models\SessionVisit;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * PATIENT_SSE_DOCS.md §7.2 / STAFF_SSE_DOCS.md §7.4 — the periodic trigger
 * for two derived-on-read, never-written values that otherwise have no event
 * to ride: the pre-start delay (Spec §12.3a) and the cascading model's live
 * in-progress-overrun term (Spec §12.2a). Both grow purely with the passage of
 * wall-clock time, so neither causes a database commit, so neither causes a
 * Laravel event — a connected client currently only sees a fresh value when
 * some unrelated mutation happens to recompute it. This command is the fix:
 * a periodic tick that recomputes both, using the exact same derivation the
 * REST endpoints and the mutation-triggered broadcasts already use, and
 * dispatches the existing broadcast pipeline only when a value has actually
 * moved.
 *
 * **No new derivation, no new domain truth.** Every calculation here already
 * exists — `SessionDelayService::preStartDelayMinutes()` and
 * `RealtimeNotifier::snapshotExpectedTimes()` / `queueMayHaveShifted()` (which
 * itself calls the cascading `ExpectedTimeResolver`/`ExpectedTimeCalculator`
 * unchanged). This command only decides *when to ask again* and *whether the
 * answer changed enough to broadcast* — the "last broadcast value" bookkeeping
 * lives in the application cache (`Cache::remember`-shaped `get`/`put`), never
 * in a column: it is disposable, rebuildable from nothing, and answers no
 * domain question on its own (constraint 1 of this task).
 *
 * **Read-only.** Nothing here writes to `session_visits` or `visits`, and
 * nothing takes the session row lock booking creation and session start use
 * (Spec §17) — this command only ever reads, so it cannot contend with either.
 *
 * **Two independent candidate sets, two independent broadcasts:**
 *
 *  - **Pre-start delay** — an `open` session, not yet started, whose planned
 *    start has passed. Same scope as `notifications:check-sessions-not-started`
 *    (`CheckSessionsNotStarted`), reused rather than redefined. Broadcasts a
 *    new `SessionDelayTicked` (staff-only — see that event's own docblock for
 *    why this is not `SessionQueueRecalculated`) whenever the floored
 *    five-minute step changes.
 *  - **In-progress overrun** — an `open` session with a currently `in_progress`
 *    visit. **Deliberately excludes `paused` sessions** (constraint 8): a
 *    pause means no consultation is actually running, and this command must
 *    not manufacture a broadcast implying one is still overrunning live while
 *    the clinic has explicitly stopped intake. Recomputes the session's live
 *    Expected Times exactly as `RealtimeNotifier::queueMayHaveShifted()`
 *    already does for a real mutation, and broadcasts the existing
 *    `SessionQueueRecalculated` for exactly the visits whose value moved.
 *
 * **Deliberately coarse candidate selection for the in-progress half.**
 * Precisely answering "is this in-progress visit's assumed end already in the
 * past" requires running the full cascade (`cascadingStartTimes()`), which
 * has no cheaper SQL-level proxy — the assumed end depends on every prior
 * rank's own state, not on this visit's `started_at` alone. Rather than
 * duplicate that computation here (which the task this command implements
 * explicitly forbids), every `open` session with *any* `in_progress` visit is
 * treated as a candidate, and the cache-based diff below is what actually
 * decides whether anything changed. Sessions are small in practice
 * (`max_patients` defaults to 60), so recomputing a handful of Expected Times
 * for a session that turns out not to have moved is cheap; this is a
 * documented simplification, not an oversight.
 */
class BroadcastLiveDelayTicks extends Command
{
    protected $signature = 'sessions:broadcast-live-delay-ticks';

    protected $description = 'بث تحديثات التأخير الحي (قبل البدء وأثناء تجاوز المعاينة الحالية) عبر البث المباشر';

    /**
     * Cache TTL for the "last broadcast" bookkeeping. Generous relative to the
     * command's own every-minute cadence — this only needs to outlive a
     * handful of missed ticks (a deploy, a slow run) before falling back to
     * "broadcast once more than strictly necessary", never "forget forever".
     */
    private const CACHE_TTL_SECONDS = 3600;

    public function handle(
        SessionSchedule $schedule,
        SessionDelayService $delay,
        RealtimeNotifier $realtime,
    ): int {
        $now = CarbonImmutable::now();
        $ticked = 0;

        $ticked += $this->tickPreStartDelays($schedule, $delay, $now);
        $ticked += $this->tickInProgressOverruns($realtime);

        $this->info("تم بث {$ticked} تحديث/تحديثات تأخير حي.");

        return self::SUCCESS;
    }

    /**
     * Spec §12.3a. Same candidate scope as `CheckSessionsNotStarted`, reused
     * rather than redefined: today's `open`, unstarted sessions whose planned
     * start has passed.
     */
    private function tickPreStartDelays(SessionSchedule $schedule, SessionDelayService $delay, CarbonImmutable $now): int
    {
        $ticked = 0;

        foreach ($this->unstartedSessions() as $session) {
            $plannedStart = $schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            );

            if ($now->lessThan($plannedStart)) {
                continue;
            }

            $minutes = $delay->preStartDelayMinutes($plannedStart, $now);
            $cacheKey = self::preStartCacheKey((int) $session->id);

            if (Cache::get($cacheKey) === $minutes) {
                continue;
            }

            Cache::put($cacheKey, $minutes, self::CACHE_TTL_SECONDS);

            // §12.3a floors at 0 for the first 0-4 minutes; nothing to
            // announce before the first real step, and no prior cached value
            // to have been silently overwritten either.
            if ($minutes < 5) {
                continue;
            }

            event(new SessionDelayTicked($session, $minutes));
            $ticked++;
        }

        return $ticked;
    }

    /**
     * Spec §12.2a's live in-progress-overrun term, reached only through
     * whatever Expected Times it moves — see this class's own docblock for
     * why the candidate scope is deliberately coarse here.
     *
     * **Found during implementation, resolved without touching the
     * calculator:** `ExpectedTimeCalculator::cascadingStartTimes()`'s live
     * in-progress term is the exact, unfloored current instant (correctly,
     * per its own docblock — it is not a patient-facing rounding case like
     * §12.3a's five-minute floor). Comparing its raw output directly between
     * ticks would therefore see "a change" on essentially every tick, purely
     * from elapsed seconds, which defeats deduplication (constraint 7). This
     * method compares snapshots at **minute granularity** to decide whether
     * to broadcast at all — constraint 7's own wording, "advanced by at least
     * a minute" — while the broadcast itself, when one happens, still goes
     * through `queueMayHaveShifted()` against the true previous snapshot and
     * reports the exact, unrounded values, identical to a real mutation's
     * broadcast. Nothing about the calculator or the payload is altered;
     * only this job's own decision of *whether* to call it is minute-aware.
     */
    private function tickInProgressOverruns(RealtimeNotifier $realtime): int
    {
        $ticked = 0;

        foreach ($this->openSessionsWithAnInProgressVisit() as $session) {
            $cacheKey = self::queueSnapshotCacheKey((int) $session->id);
            $before = Cache::get($cacheKey, []);
            $after = $realtime->snapshotExpectedTimes((int) $session->id);

            if ($this->changedByAtLeastAMinute($before, $after)) {
                // Reuses the exact mechanism a real mutation already
                // triggers: recomputes every active visit's Expected Time
                // (again — cheap for a small session) and dispatches
                // SessionQueueRecalculated for exactly what changed,
                // reporting the true, unrounded values.
                $realtime->queueMayHaveShifted($session, $before);
                $ticked++;
            }

            Cache::put($cacheKey, $after, self::CACHE_TTL_SECONDS);
        }

        return $ticked;
    }

    /**
     * @param  array<int, array{patient_id: int, expected_time: ?string}>  $before
     * @param  array<int, array{patient_id: int, expected_time: ?string}>  $after
     */
    private function changedByAtLeastAMinute(array $before, array $after): bool
    {
        $floor = static fn (array $snapshot): array => collect($snapshot)
            ->map(static function (array $state): array {
                $state['expected_time'] = $state['expected_time'] === null
                    ? null
                    : CarbonImmutable::parse($state['expected_time'])->startOfMinute()->toIso8601String();

                return $state;
            })
            ->all();

        $flooredBefore = $floor($before);
        $flooredAfter = $floor($after);

        // Sorted by key before comparing: both arrays are keyed by visit id,
        // but the underlying query carries no explicit ORDER BY, so two
        // otherwise-identical snapshots could disagree only on row order —
        // which `!==` treats as a difference for arrays. Content is what
        // matters here, not the order it arrived in.
        ksort($flooredBefore);
        ksort($flooredAfter);

        return $flooredBefore !== $flooredAfter;
    }

    /**
     * @return iterable<SessionVisit>
     */
    private function unstartedSessions(): iterable
    {
        return SessionVisit::query()
            ->where('status', 'open')
            ->whereNull('actual_started_at')
            ->with('clinic')
            ->get()
            ->filter(function (SessionVisit $session): bool {
                $timezone = $session->clinic?->timezone ?: config('app.timezone');

                return (string) $session->session_date === CarbonImmutable::now($timezone)->toDateString();
            });
    }

    /**
     * `paused` is excluded deliberately (constraint 8) — see this class's own
     * docblock.
     *
     * @return iterable<SessionVisit>
     */
    private function openSessionsWithAnInProgressVisit(): iterable
    {
        return SessionVisit::query()
            ->where('status', 'open')
            ->whereHas('visits', function ($query): void {
                $query->where('status', 'in_progress');
            })
            ->with('clinic')
            ->get();
    }

    private static function preStartCacheKey(int $sessionId): string
    {
        return "live-delay-tick:pre-start:{$sessionId}";
    }

    private static function queueSnapshotCacheKey(int $sessionId): string
    {
        return "live-delay-tick:queue-snapshot:{$sessionId}";
    }
}

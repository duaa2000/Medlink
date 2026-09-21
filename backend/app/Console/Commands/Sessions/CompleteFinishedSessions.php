<?php

namespace App\Console\Commands\Sessions;

use App\Enums\VisitStatus;
use App\Models\SessionVisit;
use App\Services\Sessions\SessionLifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Scheduling Spec §15 (amended) / STAFF_API_DOCS.md §7.5 — the clock-triggered
 * completion path.
 *
 * `SessionLifecycleService::completeIfFinished()` is normally re-evaluated by
 * the appointment write that makes the session's last appointment terminal
 * (`VisitStatusService`). That is sufficient whenever the planned end has
 * already passed by the time that happens — which the amended derivation still
 * completes immediately, in the same transaction, no tick required.
 *
 * It is **not** sufficient when every appointment turns terminal *before* the
 * planned end arrives: nothing else touches the session again, so nothing
 * re-runs the check once the clock catches up. This command is that missing
 * trigger — a periodic sweep, not a second source of truth. It changes nothing
 * about *when* a session is allowed to complete; `completeIfFinished()` alone
 * decides that, and stays a no-op for every session that is not genuinely
 * eligible.
 *
 * **Scoped to `open` sessions only**, not `paused` ones — deliberately
 * narrower than `completeIfFinished()`'s own `open`-or-`paused` eligibility.
 * A paused session is mid-interruption, not finished. `resume()` does not
 * itself call `completeIfFinished()` — it only returns the session to `open`,
 * making it a candidate for this sweep again — so a paused session whose work
 * is already all-terminal completes on the very next tick after it is
 * resumed, never while still paused, and never at the instant of resuming
 * itself. This is a conservative, deliberate choice — see
 * `docs/SESSION_COMPLETION_TIMING_CHANGE.md`'s handover for this change if
 * the product owner wants it widened later.
 *
 * The query is intentionally loose — a coarse `session_date` filter plus "no
 * non-terminal visit exists" — because the expensive, exact, per-clinic-
 * timezone check already lives in `completeIfFinished()` and is cheap to run
 * again for a small candidate set. This command must never duplicate that
 * logic; it only decides *which sessions are worth asking*.
 */
class CompleteFinishedSessions extends Command
{
    protected $signature = 'sessions:complete-finished';

    protected $description = 'إنهاء الجلسات المفتوحة التي انتهى عملها وتجاوز الوقت المخطط لانتهائها';

    public function handle(SessionLifecycleService $lifecycle): int
    {
        $completed = 0;

        foreach ($this->candidates() as $session) {
            if ($lifecycle->completeIfFinished($session)) {
                $completed++;
            }
        }

        $this->info("تم إنهاء {$completed} جلسة/جلسات تلقائيًا.");

        return self::SUCCESS;
    }

    /**
     * Open sessions with at least one appointment and none of them still
     * non-terminal. Bounded to sessions dated today (server-local) or earlier,
     * with one day of slack so a clinic ahead of the server's timezone is
     * never wrongly excluded — the exact, per-clinic-timezone comparison
     * happens inside `completeIfFinished()`, so this filter only needs to be a
     * safe superset, never the precise boundary.
     *
     * @return iterable<SessionVisit>
     */
    private function candidates(): iterable
    {
        return SessionVisit::query()
            ->where('status', 'open')
            ->whereHas('visits')
            ->whereDoesntHave('visits', function ($query): void {
                $query->whereIn('status', VisitStatus::nonTerminal());
            })
            ->where('session_date', '<=', Carbon::now()->addDay()->toDateString())
            ->with('clinic')
            ->get();
    }
}

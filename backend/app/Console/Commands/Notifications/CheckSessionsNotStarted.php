<?php

namespace App\Console\Commands\Notifications;

use App\Enums\NotificationType;
use App\Models\ClinicStaff;
use App\Models\SessionVisit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * S2 — reminds the clinic that today's session has passed its planned start and
 * nobody has started it (NOTIFICATION_SYSTEM_PLAN.md §2.2).
 *
 * **Notification-only.** It never calls SessionLifecycleService::start(), never
 * writes `actual_started_at`, and never touches any session or appointment
 * state. Scheduling Spec §7.6 is unambiguous that starting a session is an
 * explicit staff action and no scheduled process may perform it; this command
 * exists to prompt that person, not to substitute for them.
 */
class CheckSessionsNotStarted extends Command
{
    /**
     * §2.2 — a fresh reminder every 15 minutes until somebody starts the
     * session. Matches the scheduler's own cadence, so each tick either finds a
     * newly-overdue session or moves an existing one into its next bucket.
     */
    public const BUCKET_MINUTES = 15;

    protected $signature = 'notifications:check-sessions-not-started';

    protected $description = 'تنبيه الطاقم إلى جلسة اليوم التي لم تبدأ بعد';

    public function handle(
        NotificationDispatcher $dispatcher,
        NotificationRecipientResolver $recipients,
        SessionSchedule $schedule,
    ): int {
        $now = CarbonImmutable::now();
        $notified = 0;

        foreach ($this->unstartedSessions() as $session) {
            $plannedStart = $schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            );

            if ($now->lessThan($plannedStart)) {
                continue;
            }

            $bucket = intdiv($plannedStart->diffInMinutes($now, absolute: true), self::BUCKET_MINUTES);

            foreach ($recipients->staffForClinic((int) $session->clinic_id) as $staff) {
                /** @var ClinicStaff $staff */
                $dispatcher->dispatch(
                    NotificationType::StaffSessionNotStarted,
                    $staff,
                    NotificationDedupeKey::sessionNotStarted($staff, (int) $session->id, $bucket),
                    [
                        'session_id' => (string) $session->id,
                        'clinic_id' => (string) $session->clinic_id,
                        'planned_start' => $plannedStart->toIso8601String(),
                        'overdue_minutes' => (string) ($bucket * self::BUCKET_MINUTES),
                    ],
                    ['clinic_id' => (int) $session->clinic_id],
                );

                $notified++;
            }
        }

        $this->info("تم إرسال {$notified} تنبيهًا لجلسات لم تبدأ.");

        return self::SUCCESS;
    }

    /**
     * Today's sessions that are still runnable and still unstarted.
     *
     * Restricted to today deliberately. The plan gives no stop condition beyond
     * "until started or otherwise resolved", and a session left open and
     * unstarted last week satisfies that forever — it would land in a new
     * bucket every 15 minutes for the rest of time. A reminder about a past day
     * is not actionable anyway, so the day itself is the natural bound.
     *
     * `session_date` is compared against today in the *clinic's* timezone, so a
     * clinic either side of the server's does not gain or lose a day.
     *
     * @return iterable<SessionVisit>
     */
    private function unstartedSessions(): iterable
    {
        return SessionVisit::query()
            ->whereNull('actual_started_at')
            ->whereIn('status', ['open', 'paused'])
            ->with('clinic')
            ->get()
            ->filter(function (SessionVisit $session): bool {
                $timezone = $session->clinic?->timezone ?: config('app.timezone');

                return (string) $session->session_date === CarbonImmutable::now($timezone)->toDateString();
            });
    }
}

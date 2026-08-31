<?php

namespace App\Console\Commands\Notifications;

use App\Enums\NotificationType;
use App\Enums\VisitStatus;
use App\Models\ClinicStaff;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * S1 — reminds the clinic about a consultation that has run past its planned
 * duration and has not been closed (NOTIFICATION_SYSTEM_PLAN.md §2.2).
 *
 * **Notification-only.** It never completes a visit, never writes `ended_at`,
 * and never advances a status. "Finish Examination" stays a human action; this
 * only points out that it is outstanding.
 */
class CheckOpenConsultations extends Command
{
    /**
     * §2.2 — a fresh reminder every 7 minutes until the consultation is closed.
     */
    public const BUCKET_MINUTES = 7;

    protected $signature = 'notifications:check-open-consultations';

    protected $description = 'تنبيه الطاقم إلى معاينة لم يتم إنهاؤها';

    public function handle(
        NotificationDispatcher $dispatcher,
        NotificationRecipientResolver $recipients,
    ): int {
        $now = CarbonImmutable::now();
        $notified = 0;

        foreach ($this->openConsultations() as $visit) {
            $session = $visit->sessionVisit;
            $dueAt = CarbonImmutable::parse($visit->started_at)
                ->addMinutes($session->consultationDurationMinutes());

            if ($now->lessThanOrEqualTo($dueAt)) {
                continue;
            }

            $overdueMinutes = $dueAt->diffInMinutes($now, absolute: true);
            $bucket = intdiv($overdueMinutes, self::BUCKET_MINUTES);

            foreach ($recipients->staffForClinic((int) $visit->clinic_id) as $staff) {
                /** @var ClinicStaff $staff */
                $dispatcher->dispatch(
                    NotificationType::StaffConsultationOpen,
                    $staff,
                    NotificationDedupeKey::consultationOpen($staff, (int) $visit->id, $bucket),
                    [
                        'visit_id' => (string) $visit->id,
                        'session_id' => (string) $visit->session_visit_id,
                        'clinic_id' => (string) $visit->clinic_id,
                        'overdue_minutes' => (string) ($bucket * self::BUCKET_MINUTES),
                    ],
                    ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
                );

                $notified++;
            }
        }

        $this->info("تم إرسال {$notified} تنبيهًا لمعاينات مفتوحة.");

        return self::SUCCESS;
    }

    /**
     * Consultations currently under way.
     *
     * Bounded to sessions dated today, for the same reason as
     * CheckSessionsNotStarted: an appointment left `in_progress` and forgotten
     * weeks ago would otherwise generate a new bucket every 7 minutes
     * indefinitely. Within the day, the repetition is exactly what §2.2 asks
     * for.
     *
     * @return iterable<Visit>
     */
    private function openConsultations(): iterable
    {
        return Visit::query()
            ->where('status', VisitStatus::InProgress->value)
            ->whereNotNull('started_at')
            ->with(['sessionVisit.clinic'])
            ->get()
            ->filter(function (Visit $visit): bool {
                $session = $visit->sessionVisit;

                if ($session === null) {
                    return false;
                }

                $timezone = $session->clinic?->timezone ?: config('app.timezone');

                return (string) $session->session_date === CarbonImmutable::now($timezone)->toDateString();
            });
    }
}

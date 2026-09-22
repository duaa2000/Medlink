<?php

namespace App\Console\Commands\Notifications;

use App\Enums\BookingChannel;
use App\Enums\NotificationType;
use App\Enums\VisitStatus;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * P3, P3a and P4 — the appointment reminders (NOTIFICATION_SYSTEM_PLAN.md §2.1).
 *
 * P3 goes to everyone two hours before their Expected Time. P4 goes only to
 * Advance bookings, a day before the session — a Daily booking is created
 * inside the same-day window and has no meaningful point 24 hours earlier, so
 * it is excluded by the booking's own channel rather than by a date heuristic.
 *
 * P3a, half an hour before, is the one that replaces being called in. Nobody
 * calls the patient: they follow their own Expected Time, and this is the
 * notice that their turn is near and they should be at the clinic. It is the
 * only reminder that requires the patient to still be waiting — telling
 * somebody already in the consultation room that their turn is coming would
 * be nonsense.
 *
 * Read-only with respect to the domain: it derives Expected Time exactly as the
 * API does and writes nothing but notification rows. Expected Time in
 * particular is derived, never stored (Scheduling Spec §20.2).
 *
 * Each reminder is claimed once per visit, so the five-minute cadence does not
 * matter to correctness — the first tick inside a window sends, and every later
 * tick is rejected by the dedupe key.
 */
class SendAppointmentReminders extends Command
{
    /** §2.1 P3. */
    private const MINUTES_BEFORE_EXPECTED_TIME = 2 * 60;

    /** §2.1 P3a — the turn is near, be at the clinic. */
    private const MINUTES_TURN_IS_NEAR = 30;

    /** §2.1 P4, Advance bookings only. */
    private const MINUTES_BEFORE_SESSION = 24 * 60;

    protected $signature = 'notifications:send-appointment-reminders';

    protected $description = 'إرسال تذكيرات المواعيد للمرضى';

    public function handle(
        NotificationDispatcher $dispatcher,
        ExpectedTimeResolver $expectedTimes,
        SessionSchedule $schedule,
    ): int {
        $now = CarbonImmutable::now();
        $sent = 0;

        foreach ($this->upcomingVisits() as $visit) {
            $patient = $visit->clinicPatient?->patient;

            if ($patient === null) {
                continue;
            }

            $sent += $this->remindBeforeExpectedTime($dispatcher, $expectedTimes, $visit, $patient, $now);
            $sent += $this->remindTurnIsNear($dispatcher, $expectedTimes, $visit, $patient, $now);
            $sent += $this->remindDayBefore($dispatcher, $schedule, $visit, $patient, $now);
        }

        $this->info("تم إرسال {$sent} تذكيرًا.");

        return self::SUCCESS;
    }

    /**
     * P3 — fires on the first run where the appointment is within two hours and
     * has not yet come round.
     */
    private function remindBeforeExpectedTime(
        NotificationDispatcher $dispatcher,
        ExpectedTimeResolver $expectedTimes,
        Visit $visit,
        Patient $patient,
        CarbonImmutable $now,
    ): int {
        $expectedAt = $expectedTimes->forVisit($visit);

        if ($expectedAt === null || ! $this->fallsInWindow($expectedAt, $now, self::MINUTES_BEFORE_EXPECTED_TIME)) {
            return 0;
        }

        $dispatcher->dispatch(
            NotificationType::AppointmentReminder,
            $patient,
            NotificationDedupeKey::appointmentReminder(NotificationType::AppointmentReminder, $patient, (int) $visit->id),
            [
                'visit_id' => (string) $visit->id,
                'session_id' => (string) $visit->session_visit_id,
                'clinic_id' => (string) $visit->clinic_id,
                'expected_time' => $expectedAt->toIso8601String(),
            ],
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );

        return 1;
    }

    /**
     * P3a — half an hour before the Expected Time, to a patient who is still
     * waiting.
     *
     * The status check is what keeps this honest. `booked` is the only state
     * in which "your turn is near, please be at the clinic" is true: a patient
     * already `in_progress` is in the room, and a `deferred` one is late and
     * present, so both would be told to come to a place they are standing in.
     *
     * Expected Time only ever moves later (Spec §12.6), so a reminder sent on
     * the value current at this moment can only ever turn out to have been
     * early — never late. Being told to set off early is the safe direction.
     */
    private function remindTurnIsNear(
        NotificationDispatcher $dispatcher,
        ExpectedTimeResolver $expectedTimes,
        Visit $visit,
        Patient $patient,
        CarbonImmutable $now,
    ): int {
        if ($visit->status !== VisitStatus::Booked->value) {
            return 0;
        }

        $expectedAt = $expectedTimes->forVisit($visit);

        if ($expectedAt === null || ! $this->fallsInWindow($expectedAt, $now, self::MINUTES_TURN_IS_NEAR)) {
            return 0;
        }

        $dispatcher->dispatch(
            NotificationType::AppointmentReminder30m,
            $patient,
            NotificationDedupeKey::appointmentReminder(NotificationType::AppointmentReminder30m, $patient, (int) $visit->id),
            [
                'visit_id' => (string) $visit->id,
                'session_id' => (string) $visit->session_visit_id,
                'clinic_id' => (string) $visit->clinic_id,
                'expected_time' => $expectedAt->toIso8601String(),
            ],
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );

        return 1;
    }

    /**
     * P4 — Advance bookings only, a day before the session's planned start.
     */
    private function remindDayBefore(
        NotificationDispatcher $dispatcher,
        SessionSchedule $schedule,
        Visit $visit,
        Patient $patient,
        CarbonImmutable $now,
    ): int {
        if ($visit->booking_channel !== BookingChannel::Advance->value) {
            return 0;
        }

        $session = $visit->sessionVisit;

        $plannedStart = $schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $session->clinic?->timezone,
        );

        if (! $this->fallsInWindow($plannedStart, $now, self::MINUTES_BEFORE_SESSION)) {
            return 0;
        }

        $dispatcher->dispatch(
            NotificationType::AppointmentReminder24h,
            $patient,
            NotificationDedupeKey::appointmentReminder(NotificationType::AppointmentReminder24h, $patient, (int) $visit->id),
            [
                'visit_id' => (string) $visit->id,
                'session_id' => (string) $visit->session_visit_id,
                'clinic_id' => (string) $visit->clinic_id,
                'session_date' => (string) $session->session_date,
            ],
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );

        return 1;
    }

    /**
     * Inside the reminder's lead time, and not already past.
     *
     * The lower bound matters: without it, every run would keep matching an
     * appointment whose time has come and gone, and a patient could be reminded
     * about an appointment they are already sitting in.
     */
    private function fallsInWindow(CarbonImmutable $moment, CarbonImmutable $now, int $minutesBefore): bool
    {
        return $moment->greaterThan($now)
            && $moment->lessThanOrEqualTo($now->addMinutes($minutesBefore));
    }

    /**
     * Appointments that could plausibly be due a reminder.
     *
     * Non-terminal only — a cancelled, completed or missed appointment is never
     * reminded about — and limited to the next couple of days, which comfortably
     * covers both windows without scanning the whole table.
     *
     * @return iterable<Visit>
     */
    private function upcomingVisits(): iterable
    {
        $today = CarbonImmutable::now()->toDateString();
        $horizon = CarbonImmutable::now()->addDays(2)->toDateString();

        return Visit::query()
            ->whereIn('status', VisitStatus::nonTerminal())
            ->whereHas('sessionVisit', fn ($query) => $query
                ->whereBetween('session_date', [$today, $horizon])
                ->whereIn('status', ['open', 'paused']))
            ->with(['sessionVisit.clinic', 'clinicPatient.patient'])
            ->get();
    }
}

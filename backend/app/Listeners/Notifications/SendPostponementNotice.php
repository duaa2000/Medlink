<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Events\VisitPostponed;
use App\Models\ClinicStaff;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;

/**
 * P9 and S5 — the postponed patient's own notice, and the clinic's copy of it
 * (NOTIFICATION_SYSTEM_PLAN.md §2, deferral lifted by product decision).
 *
 * One type for both the same-day and different-day path: `is_different_day`
 * on the payload is what a client uses to phrase the two differently, not a
 * separate NotificationType.
 *
 * The doctor's name travels in the payload deliberately, unlike every other
 * type here — it is public clinic-directory information, not clinical or
 * patient detail, so including it does not touch the no-PHI-over-FCM
 * invariant `FcmChannel` otherwise holds. The patient's own name is not
 * included: the app already knows the name of its own logged-in patient
 * without the server repeating it over FCM.
 */
class SendPostponementNotice
{
    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationRecipientResolver $recipients,
    ) {}

    public function handle(VisitPostponed $event): void
    {
        $patient = $event->sourceVisit->clinicPatient?->patient;

        if ($patient === null) {
            return;
        }

        $this->dispatcher->dispatch(
            NotificationType::Postponement,
            $patient,
            NotificationDedupeKey::postponement($patient, (int) $event->sourceVisit->id),
            $this->payload($event),
            ['clinic_id' => (int) $event->newVisit->clinic_id, 'visit_id' => (int) $event->newVisit->id],
        );

        $this->recipients->staffForClinic((int) $event->newVisit->clinic_id)
            ->each(function (ClinicStaff $staff) use ($event): void {
                $this->dispatcher->dispatch(
                    NotificationType::StaffPostponement,
                    $staff,
                    NotificationDedupeKey::staffPostponement($staff, (int) $event->sourceVisit->id),
                    $this->payload($event),
                    ['clinic_id' => (int) $event->newVisit->clinic_id, 'visit_id' => (int) $event->newVisit->id],
                );
            });
    }

    /**
     * @return array<string, string>
     */
    private function payload(VisitPostponed $event): array
    {
        $newVisit = $event->newVisit;

        return array_filter([
            'visit_id' => (string) $newVisit->id,
            'previous_visit_id' => (string) $event->sourceVisit->id,
            'session_id' => (string) $newVisit->session_visit_id,
            'clinic_id' => (string) $newVisit->clinic_id,
            'is_different_day' => $event->isDifferentDay ? '1' : '0',
            'queue_number' => $newVisit->queue_number === null ? null : (string) $newVisit->queue_number,
            'expected_time' => $event->expectedTime,
            'doctor_name' => $newVisit->clinic?->doctor?->full_name,
        ], fn (?string $value): bool => $value !== null);
    }
}

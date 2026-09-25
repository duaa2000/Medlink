<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Events\VisitChanged;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;

/**
 * P7, P8 and S3 — the three notices one cancellation can owe
 * (NOTIFICATION_SYSTEM_PLAN.md §2.1, §2.2).
 *
 * They share a listener because they share a trigger, not because they are the
 * same message: who cancelled decides who needs telling. A patient cancelling
 * gets an acknowledgement and the clinic gets an alert; staff cancelling means
 * the patient must be told, and the clinic already knows.
 */
class SendCancellationNotice
{
    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationRecipientResolver $recipients,
    ) {}

    public function handle(VisitChanged $event): void
    {
        if ($event->changeType !== 'cancelled') {
            return;
        }

        $visit = $event->visit;
        $patient = $visit->clinicPatient?->patient;

        if ($patient === null) {
            return;
        }

        $actorType = $event->actor['type'] ?? 'staff';

        $this->notifyPatient($visit, $patient, $actorType);

        if ($actorType === 'patient') {
            $this->notifyClinic($visit);
        }
    }

    /**
     * P7 when the patient cancelled (an acknowledgement of their own action),
     * P8 when staff did (news they could not otherwise have). Both are
     * `cancellation`; the actor is what keeps their dedupe keys apart, so a
     * visit cancelled by staff after a patient's own attempt cannot silently
     * suppress the second notice.
     */
    private function notifyPatient(Visit $visit, Patient $patient, string $actorType): void
    {
        $this->dispatcher->dispatch(
            NotificationType::Cancellation,
            $patient,
            NotificationDedupeKey::cancellation($patient, (int) $visit->id, $actorType),
            [
                'visit_id' => (string) $visit->id,
                'session_id' => (string) $visit->session_visit_id,
                'clinic_id' => (string) $visit->clinic_id,
                'cancelled_by' => $actorType,
                // Public clinic-directory information, not PHI — the same
                // policy already applied to the postponement notice (P9).
                'doctor_name' => $visit->clinic->doctor->full_name,
                // The visit's own attendee, not necessarily the account
                // holder's name (family bookings) — disambiguates which
                // appointment this is, unlike the patient's own account name.
                'attendee_name' => $visit->attendee_name,
            ],
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );
    }

    /**
     * S3 — every staff member the resolver names gets their own copy, so a
     * clinic with two secretaries does not have one of them silently
     * deduplicated away.
     */
    private function notifyClinic(Visit $visit): void
    {
        $this->recipients->staffForClinic((int) $visit->clinic_id)
            ->each(function (ClinicStaff $staff) use ($visit): void {
                $this->dispatcher->dispatch(
                    NotificationType::StaffPatientCancelled,
                    $staff,
                    NotificationDedupeKey::staffPatientCancelled($staff, (int) $visit->id),
                    [
                        'visit_id' => (string) $visit->id,
                        'session_id' => (string) $visit->session_visit_id,
                        'clinic_id' => (string) $visit->clinic_id,
                    ],
                    ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
                );
            });
    }
}

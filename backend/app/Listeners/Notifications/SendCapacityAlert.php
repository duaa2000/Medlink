<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Events\CapacityThresholdReached;
use App\Models\ClinicStaff;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationRecipientResolver;

/**
 * S4 — tells the clinic when a session has filled up, and again with each
 * booking beyond that (NOTIFICATION_SYSTEM_PLAN.md §2.2).
 *
 * Informational only. The booking that triggered it is already committed, and
 * this notice neither gates nor revisits it.
 */
class SendCapacityAlert
{
    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly NotificationRecipientResolver $recipients,
    ) {}

    public function handle(CapacityThresholdReached $event): void
    {
        $session = $event->session;
        $assessment = $event->assessment;

        $this->recipients->staffForClinic((int) $session->clinic_id)
            ->each(function (ClinicStaff $staff) use ($session, $assessment): void {
                $this->dispatcher->dispatch(
                    NotificationType::StaffCapacityReached,
                    $staff,
                    // Keyed on the resulting booked count, which is what makes
                    // "once at capacity, then once per further booking" fall out
                    // of the key rather than needing a counter anywhere.
                    NotificationDedupeKey::capacityReached($staff, (int) $session->id, $assessment->resultingActive),
                    [
                        'session_id' => (string) $session->id,
                        'clinic_id' => (string) $session->clinic_id,
                        'max_patients' => (string) $assessment->maxPatients,
                        'active_booked_visits' => (string) $assessment->resultingActive,
                        // A live derived value, computed for this message only.
                        // Scheduling Spec §20.2 forbids persisting it, and
                        // nothing here does.
                        'over_capacity_count' => (string) $assessment->resultingOverCapacity,
                    ],
                    ['clinic_id' => (int) $session->clinic_id],
                );
            });
    }
}

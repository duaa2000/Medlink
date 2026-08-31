<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Enums\VisitStatus;
use App\Events\SessionLifecycleChanged;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;

/**
 * P6 — the urgent notice owed to patients whose appointment will not now happen
 * as planned (NOTIFICATION_SYSTEM_PLAN.md §2.1, §2.3).
 *
 * Reacts to a committed session close or cancellation. It does not own, alter
 * or authorize those actions; §2.3 is explicit that the notification system's
 * responsibility begins after the outcome is a fact.
 *
 * Worth knowing when reading this: in practice only `cancelled` ever has an
 * audience. A session reaches `completed` by derivation — once no appointment
 * is still waiting or active (SessionLifecycleService::completeIfFinished) —
 * so the set of stranded patients is empty by construction. The `completed`
 * branch is kept because the emptiness is a property of how completion is
 * currently derived, not a rule, and it would be wrong to leave the case
 * unhandled if completion ever becomes an explicit action.
 */
class SendEmergencyNotice
{
    private const URGENT_TRANSITIONS = ['completed', 'cancelled'];

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(SessionLifecycleChanged $event): void
    {
        if (! in_array($event->transition, self::URGENT_TRANSITIONS, true)) {
            return;
        }

        $session = $event->session;

        foreach ($this->strandedPatients($event) as $patient) {
            $this->dispatcher->dispatch(
                NotificationType::EmergencyNotice,
                $patient,
                NotificationDedupeKey::emergencyNotice($patient, (int) $session->id, $event->transition),
                [
                    'session_id' => (string) $session->id,
                    'clinic_id' => (string) $session->clinic_id,
                    'transition' => $event->transition,
                ],
                ['clinic_id' => (int) $session->clinic_id],
            );
        }
    }

    /**
     * The patients this transition left without the appointment they were
     * waiting for.
     *
     * Prefers the ids the event carries, because a cancellation has already
     * rewritten the rows it affected and they can no longer be told apart from
     * appointments cancelled hours earlier by the patients themselves. Falls
     * back to querying live appointments for a transition that ends the session
     * without ending them.
     *
     * @return iterable<Patient>
     */
    private function strandedPatients(SessionLifecycleChanged $event): iterable
    {
        if ($event->affectedPatientIds !== []) {
            return Patient::query()->whereIn('id', $event->affectedPatientIds)->get();
        }

        return $this->patientsStillWaiting($event->session);
    }

    /**
     * @return iterable<Patient>
     */
    private function patientsStillWaiting(SessionVisit $session): iterable
    {
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereIn('status', VisitStatus::nonTerminal())
            ->with('clinicPatient.patient')
            ->get()
            ->map(fn (Visit $visit): ?Patient => $visit->clinicPatient?->patient)
            ->filter()
            ->unique('id')
            ->values();
    }
}

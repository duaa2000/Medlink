<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Enums\VisitStatus;
use App\Events\SessionLifecycleChanged;
use App\Events\SessionQueueRecalculated;
use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;

/**
 * P5 — tells waiting patients each time the session falls a further half hour
 * behind (NOTIFICATION_SYSTEM_PLAN.md §2.1).
 *
 * Bound to both events that can move the accumulator: a lifecycle transition
 * (starting freezes the pre-start delay, resuming adds the interruption) and a
 * queue recalculation (a consultation finishing late). Being told twice for one
 * change costs nothing — both land on the same 30-minute bucket, and the second
 * claim is rejected by the unique key rather than sent.
 *
 * **Only the accumulated delay of a started session is visible here.** While a
 * session is unstarted its delay is derived from the clock and stored nowhere
 * (Scheduling Spec §12.3a), so it grows without any event to react to. Nothing
 * in Phase 2 or 3 notifies patients about that; S2 covers the staff side of the
 * same situation.
 */
class SendDelayNotice
{
    /**
     * §2.1 — a new notice per additional 30 minutes, not per minute and not per
     * recalculation.
     */
    private const BUCKET_MINUTES = 30;

    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(SessionLifecycleChanged|SessionQueueRecalculated $event): void
    {
        $session = $event->session;
        $bucket = intdiv($this->delayMinutes($session), self::BUCKET_MINUTES);

        // Below the first full step there is nothing to announce. A patient is
        // not told the clinic is running late over a few minutes.
        if ($bucket < 1) {
            return;
        }

        foreach ($this->waitingPatients($session) as $visit) {
            /** @var Patient $patient */
            $patient = $visit->clinicPatient->patient;

            $this->dispatcher->dispatch(
                NotificationType::DelayNotice,
                $patient,
                NotificationDedupeKey::delayNotice($patient, (int) $session->id, $bucket),
                [
                    'visit_id' => (string) $visit->id,
                    'session_id' => (string) $session->id,
                    'clinic_id' => (string) $session->clinic_id,
                    'delay_minutes' => (string) ($bucket * self::BUCKET_MINUTES),
                ],
                ['clinic_id' => (int) $session->clinic_id, 'visit_id' => (int) $visit->id],
            );
        }
    }

    private function delayMinutes(SessionVisit $session): int
    {
        return intdiv((int) $session->accumulated_delay_seconds, 60);
    }

    /**
     * Patients whose turn has not come yet.
     *
     * `booked` only, deliberately: `called`, `in_progress` and `deferred` all
     * mean the patient's turn has already been reached, and telling somebody
     * sitting in the consulting room that the clinic is running late is noise.
     *
     * @return iterable<Visit>
     */
    private function waitingPatients(SessionVisit $session): iterable
    {
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', VisitStatus::Booked->value)
            ->with('clinicPatient.patient')
            ->get()
            ->filter(fn (Visit $visit): bool => $visit->clinicPatient?->patient !== null);
    }
}

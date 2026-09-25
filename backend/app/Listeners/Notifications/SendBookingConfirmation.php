<?php

namespace App\Listeners\Notifications;

use App\Enums\NotificationType;
use App\Events\VisitChanged;
use App\Models\Visit;
use App\Services\Notifications\NotificationDedupeKey;
use App\Services\Notifications\NotificationDispatcher;

/**
 * P2 — confirms a booking to the patient who now holds it
 * (NOTIFICATION_SYSTEM_PLAN.md §2.1).
 *
 * Fires for staff-entered bookings too: the confirmation belongs to whoever the
 * appointment is *for*, not to whoever typed it in.
 */
class SendBookingConfirmation
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(VisitChanged $event): void
    {
        if ($event->changeType !== 'booked') {
            return;
        }

        $visit = $event->visit;
        $patient = $visit->clinicPatient?->patient;

        if ($patient === null) {
            return;
        }

        $this->dispatcher->dispatch(
            NotificationType::BookingConfirmation,
            $patient,
            NotificationDedupeKey::bookingConfirmation($patient, (int) $visit->id),
            $this->payload($visit, $event->expectedTime),
            ['clinic_id' => (int) $visit->clinic_id, 'visit_id' => (int) $visit->id],
        );
    }

    /**
     * Data-only and identifier-shaped (§5.1). The queue number is included
     * because the patient is shown it on the success screen; when none has been
     * assigned yet it is simply absent, never a placeholder — a patient must
     * not see a number that later changes (Booking Policy invariant).
     *
     * @return array<string, string>
     */
    private function payload(Visit $visit, ?string $expectedTime): array
    {
        return array_filter([
            'visit_id' => (string) $visit->id,
            'session_id' => (string) $visit->session_visit_id,
            'clinic_id' => (string) $visit->clinic_id,
            'booking_channel' => (string) $visit->booking_channel,
            'queue_number' => $visit->queue_number === null ? null : (string) $visit->queue_number,
            'expected_time' => $expectedTime,
            // Public clinic-directory information, not PHI — same policy as
            // the cancellation and postponement notices.
            'doctor_name' => $visit->clinic->doctor->full_name,
            // The visit's own attendee, not necessarily the account holder's
            // name (family bookings); null when none was entered.
            'attendee_name' => $visit->attendee_name,
        ], fn (?string $value): bool => $value !== null);
    }
}

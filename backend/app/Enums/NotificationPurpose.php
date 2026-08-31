<?php

namespace App\Enums;

/**
 * The values `notifications.purpose` may hold.
 *
 * The first five predate the notification system — they were created with the
 * table in 2026_08_11_000015 — and keep their exact spelling so no existing row
 * or reader changes meaning. The last five were added by
 * 2026_08_29_000001 for the catalogue entries that had no home
 * (NOTIFICATION_SYSTEM_PLAN.md §3.6, plus the two the catalogue implies).
 *
 * NotificationType::purpose() is the only mapping from a catalogue entry to one
 * of these.
 */
enum NotificationPurpose: string
{
    case Reminder = 'reminder';
    case Confirmation24h = 'confirmation_24h';
    case QueueUpdate = 'queue_update';
    case EmergencyNotice = 'emergency_notice';
    case Cancellation = 'cancellation';

    case BookingConfirmation = 'booking_confirmation';
    case StaffPatientCancelled = 'staff_patient_cancelled';
    case StaffConsultationOpen = 'staff_consultation_open';
    case StaffSessionNotStarted = 'staff_session_not_started';
    case StaffCapacityReached = 'staff_capacity_reached';
}

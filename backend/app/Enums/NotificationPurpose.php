<?php

namespace App\Enums;

/**
 * The values `notifications.purpose` may hold.
 *
 * The first five predate the notification system — they were created with the
 * table in 2026_08_11_000015 — and keep their exact spelling so no existing row
 * or reader changes meaning. The next five were added by
 * 2026_08_29_000001 for the catalogue entries that had no home
 * (NOTIFICATION_SYSTEM_PLAN.md §3.6, plus the two the catalogue implies), and
 * the last by 2026_09_18_000001 for the half-hour reminder (§2.1 P3a).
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

    case Reminder30m = 'reminder_30m';

    case Postponement = 'postponement';
    case StaffPostponement = 'staff_postponement';
    case ScheduleTemplateChange = 'schedule_template_change';

    case IdentityCorrection = 'identity_correction';
}

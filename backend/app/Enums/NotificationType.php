<?php

namespace App\Enums;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §2 — one case per catalogue entry, and the key
 * under which config/notifications.php states that entry's channels (§3.1).
 *
 * Distinct from NotificationPurpose, which is what the `notifications.purpose`
 * column stores. The two are deliberately not the same enum: `purpose` predates
 * this feature and several of its values already cover more than one catalogue
 * entry, so collapsing them would either rename existing column values or
 * duplicate them. purpose() below is the only place that mapping is stated.
 *
 * P9 (postponement) was deferred indefinitely in §7.1 pending a product
 * decision on whether to notify at all; that decision has since been made
 * (approved, one type covering both the same-day and different-day path —
 * see Postponement / StaffPostponement below and PostponementService::publish()).
 */
enum NotificationType: string
{
    // Patient-facing (§2.1).
    case BookingConfirmation = 'booking_confirmation';
    case AppointmentReminder = 'appointment_reminder';
    case AppointmentReminder30m = 'appointment_reminder_30m';
    case AppointmentReminder24h = 'appointment_reminder_24h';
    case DelayNotice = 'delay_notice';
    case EmergencyNotice = 'emergency_notice';
    case Cancellation = 'cancellation';

    /**
     * P9 — a postponed appointment's own notice (Scheduling Spec §11a). Fires
     * for both the same-day and different-day path alike; the payload's
     * `is_different_day` flag is what a client would use to phrase the two
     * differently, not a separate type.
     */
    case Postponement = 'postponement';

    /**
     * A clinic-initiated weekly-template edit changed this future appointment's
     * Expected Time without cancelling/re-booking it.
     */
    case ScheduleTemplateChange = 'schedule_template_change';

    /**
     * A staff-directed phone correction relinked this visit away from a
     * patient it was mistakenly attached to. Data-only, like every FCM
     * payload here (§5.1): the client renders its own generic, localized
     * text from the type alone — nothing about the other patient, the visit,
     * or any clinical detail ever travels in the payload.
     */
    case IdentityCorrection = 'identity_correction';

    // Staff-facing (§2.2).
    case StaffConsultationOpen = 'staff_consultation_open';
    case StaffSessionNotStarted = 'staff_session_not_started';
    case StaffPatientCancelled = 'staff_patient_cancelled';
    case StaffCapacityReached = 'staff_capacity_reached';

    /**
     * S5 — the clinic's own copy of P9, on the same one-type-per-day-shape
     * basis.
     */
    case StaffPostponement = 'staff_postponement';

    /**
     * The `notifications.purpose` value a row of this type is stored under.
     *
     * Five types reuse a value the column already had; five needed a new one
     * (see the migration's note). AppointmentReminder24h → `confirmation_24h`
     * is the mapping §2.1 P4 calls for by name.
     *
     * AppointmentReminder30m has its own `reminder_30m` rather than sharing
     * `reminder` with the two-hour reminder: one purpose per type is a
     * structural rule of the table, and a reader that groups by purpose — the
     * ledger, the patient's own notification list — must be able to tell the
     * two reminders apart.
     */
    public function purpose(): NotificationPurpose
    {
        return match ($this) {
            self::BookingConfirmation => NotificationPurpose::BookingConfirmation,
            self::AppointmentReminder => NotificationPurpose::Reminder,
            self::AppointmentReminder30m => NotificationPurpose::Reminder30m,
            self::AppointmentReminder24h => NotificationPurpose::Confirmation24h,
            self::DelayNotice => NotificationPurpose::QueueUpdate,
            self::EmergencyNotice => NotificationPurpose::EmergencyNotice,
            self::Cancellation => NotificationPurpose::Cancellation,
            self::Postponement => NotificationPurpose::Postponement,
            self::ScheduleTemplateChange => NotificationPurpose::ScheduleTemplateChange,
            self::IdentityCorrection => NotificationPurpose::IdentityCorrection,
            self::StaffConsultationOpen => NotificationPurpose::StaffConsultationOpen,
            self::StaffSessionNotStarted => NotificationPurpose::StaffSessionNotStarted,
            self::StaffPatientCancelled => NotificationPurpose::StaffPatientCancelled,
            self::StaffCapacityReached => NotificationPurpose::StaffCapacityReached,
            self::StaffPostponement => NotificationPurpose::StaffPostponement,
        };
    }

    /**
     * The channels this type is delivered on, from config (§3.1).
     *
     * Reading config here rather than in each Notification's via() is what
     * makes "which channel(s) for this type" a configuration decision:
     * switching a type to SMS later touches config/notifications.php and
     * nothing else.
     *
     * @return list<NotificationChannel>
     */
    public function channels(): array
    {
        /** @var list<string> $configured */
        $configured = config('notifications.channels.'.$this->value, []);

        return array_values(array_filter(
            array_map(NotificationChannel::tryFrom(...), $configured),
        ));
    }

    /**
     * Whether the recipient is a ClinicStaff member rather than a Patient.
     * Decides which of the two recipient columns a row of this type fills.
     */
    public function isStaffFacing(): bool
    {
        return match ($this) {
            self::StaffConsultationOpen,
            self::StaffSessionNotStarted,
            self::StaffPatientCancelled,
            self::StaffCapacityReached,
            self::StaffPostponement => true,
            default => false,
        };
    }
}

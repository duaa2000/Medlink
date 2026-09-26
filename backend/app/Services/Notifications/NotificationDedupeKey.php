<?php

namespace App\Services\Notifications;

use App\Enums\NotificationType;
use App\Models\ClinicStaff;
use App\Models\Patient;

/**
 * Builds the `notifications.dedupe_key` values that enforce every
 * "send this at most once" rule in NOTIFICATION_SYSTEM_PLAN.md §2.
 *
 * One place, so the rules can be read side by side. The recipient is always
 * part of the key: several secretaries may each need their own copy of the same
 * staff notice, and a cancellation is announced to both the patient and the
 * clinic — without the recipient, the second of each pair would be silently
 * swallowed as a duplicate.
 */
final class NotificationDedupeKey
{
    /**
     * @param  string  $scope  What makes this notification unique beyond its
     *                         type and recipient — the visit, or the session
     *                         plus the repeat bucket it falls in.
     */
    public static function build(NotificationType $type, Patient|ClinicStaff $recipient, string $scope): string
    {
        return implode(':', [
            $type->value,
            $scope,
            $recipient->getMorphClass(),
            (string) $recipient->getKey(),
        ]);
    }

    /**
     * P2 — one confirmation per booking.
     */
    public static function bookingConfirmation(Patient $patient, int $visitId): string
    {
        return self::build(NotificationType::BookingConfirmation, $patient, "visit={$visitId}");
    }

    /**
     * P7 / P8 — a cancellation is announced once per visit *per actor*, so the
     * patient's own confirmation and a staff-initiated notice remain distinct
     * even though both are `cancellation`.
     */
    public static function cancellation(Patient $patient, int $visitId, string $actorType): string
    {
        return self::build(NotificationType::Cancellation, $patient, "visit={$visitId}:actor={$actorType}");
    }

    /**
     * S3 — the clinic's copy of a patient-initiated cancellation.
     */
    public static function staffPatientCancelled(ClinicStaff $staff, int $visitId): string
    {
        return self::build(NotificationType::StaffPatientCancelled, $staff, "visit={$visitId}");
    }

    /**
     * P5 — one notice per patient per completed 30-minute step of delay (§2.1).
     * The bucket, not the raw minute count, is what makes a step unique.
     */
    public static function delayNotice(Patient $patient, int $sessionId, int $bucket): string
    {
        return self::build(NotificationType::DelayNotice, $patient, "session={$sessionId}:bucket={$bucket}");
    }

    /**
     * P6 — one urgent notice per patient per session transition (§2.3).
     */
    public static function emergencyNotice(Patient $patient, int $sessionId, string $transition): string
    {
        return self::build(NotificationType::EmergencyNotice, $patient, "session={$sessionId}:transition={$transition}");
    }

    /**
     * S4 — one alert per staff member per distinct booked count at or beyond
     * capacity, which is exactly "the exactly-at-capacity crossing, then each
     * subsequent over-capacity booking" (§2.2).
     */
    public static function capacityReached(ClinicStaff $staff, int $sessionId, int $activeBooked): string
    {
        return self::build(NotificationType::StaffCapacityReached, $staff, "session={$sessionId}:active={$activeBooked}");
    }

    /**
     * S1 — repeats every 7 minutes while a consultation stays open (§2.2).
     */
    public static function consultationOpen(ClinicStaff $staff, int $visitId, int $bucket): string
    {
        return self::build(NotificationType::StaffConsultationOpen, $staff, "visit={$visitId}:bucket={$bucket}");
    }

    /**
     * S2 — repeats every 15 minutes while a session stays unstarted (§2.2).
     */
    public static function sessionNotStarted(ClinicStaff $staff, int $sessionId, int $bucket): string
    {
        return self::build(NotificationType::StaffSessionNotStarted, $staff, "session={$sessionId}:bucket={$bucket}");
    }

    /**
     * P3 / P4 — one reminder per visit per reminder window.
     */
    public static function appointmentReminder(NotificationType $type, Patient $patient, int $visitId): string
    {
        return self::build($type, $patient, "visit={$visitId}");
    }

    /**
     * P9 — one postponement notice per moved appointment, keyed on the
     * appointment the patient was moved *from* (§11a: the source keeps its
     * own id and queue_number, so it is the one stable identity a postponed
     * visit has across the move).
     */
    public static function postponement(Patient $patient, int $previousVisitId): string
    {
        return self::build(NotificationType::Postponement, $patient, "visit={$previousVisitId}");
    }

    public static function scheduleTemplateChange(Patient $patient, int $visitId, string $expectedTime): string
    {
        return self::build(NotificationType::ScheduleTemplateChange, $patient, "visit={$visitId}:expected={$expectedTime}");
    }

    /**
     * One notice per corrected visit — keyed on the visit itself, since a
     * given visit can only ever be relinked away from one wrongly-attached
     * patient once.
     */
    public static function identityCorrection(Patient $patient, int $visitId): string
    {
        return self::build(NotificationType::IdentityCorrection, $patient, "visit={$visitId}");
    }

    /**
     * S5 — the clinic's own copy of P9, same key shape as staffPatientCancelled.
     */
    public static function staffPostponement(ClinicStaff $staff, int $previousVisitId): string
    {
        return self::build(NotificationType::StaffPostponement, $staff, "visit={$previousVisitId}");
    }
}

<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Models\ClinicStaff;
use App\Models\Notification;
use App\Models\Patient;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Writes and settles `notifications` rows (NOTIFICATION_SYSTEM_PLAN.md §3.6).
 *
 * The claim is the deduplication: inserting the row *is* how a sender asserts
 * that this notification has not already been raised. Because `dedupe_key` is
 * uniquely indexed, two workers racing on the same event produce one insert and
 * one rejection, and the loser simply stops — no check-then-insert window for a
 * concurrent scheduler tick or a retried job to slip through (CLAUDE.md §8).
 */
class NotificationLedger
{
    /**
     * Claims the right to send, or returns null if it is already claimed.
     *
     * @param  array{clinic_id: int, visit_id?: int|null}  $context
     */
    public function claim(
        NotificationType $type,
        Patient|ClinicStaff $recipient,
        NotificationChannel $channel,
        string $dedupeKey,
        array $context,
    ): ?Notification {
        $notification = new Notification([
            'clinic_id' => $context['clinic_id'],
            'visit_id' => $context['visit_id'] ?? null,
            'purpose' => $type->purpose(),
            'channel' => $channel,
            'status' => NotificationStatus::Pending,
            'dedupe_key' => $dedupeKey,
            'requested_at' => now(),
        ]);

        $this->assignRecipient($notification, $type, $recipient);

        if (! $notification->hasExactlyOneRecipient()) {
            throw new LogicException("Notification of type {$type->value} resolved no single recipient.");
        }

        try {
            $notification->save();
        } catch (UniqueConstraintViolationException) {
            // Already raised. The rule this key encodes has been honoured by
            // whoever got here first, so there is nothing to do and nothing
            // wrong.
            return null;
        }

        return $notification;
    }

    public function markSent(Notification $notification, ?string $providerMessageId): void
    {
        $notification->forceFill([
            'status' => NotificationStatus::Sent,
            'sent_at' => now(),
            'provider_message_id' => $providerMessageId,
            'failure_reason' => null,
        ])->save();
    }

    /**
     * @param  string  $reason  A short code — `no_token`, `token_invalid`,
     *                          `http_503`. Never a provider body or anything
     *                          derived from patient data.
     */
    public function markFailed(Notification $notification, string $reason): void
    {
        $notification->forceFill([
            'status' => NotificationStatus::Failed,
            'failure_reason' => $reason,
        ])->save();
    }

    /**
     * A staff-facing type is addressed to the staff column and a patient-facing
     * one to the patient column — never both, and never the wrong one. Taking
     * the answer from the type rather than from the recipient's class means a
     * miswired listener fails loudly here instead of quietly filing a staff
     * alert against a patient.
     */
    private function assignRecipient(
        Notification $notification,
        NotificationType $type,
        Patient|ClinicStaff $recipient,
    ): void {
        if ($type->isStaffFacing()) {
            if (! $recipient instanceof ClinicStaff) {
                throw new LogicException("{$type->value} is staff-facing but was given a patient recipient.");
            }

            $notification->clinic_staff_id = $recipient->getKey();

            return;
        }

        if (! $recipient instanceof Patient) {
            throw new LogicException("{$type->value} is patient-facing but was given a staff recipient.");
        }

        $notification->patient_id = $recipient->getKey();
    }
}

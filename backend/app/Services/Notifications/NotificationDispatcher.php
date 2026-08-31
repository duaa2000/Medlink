<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationType;
use App\Jobs\SendFcmNotification;
use App\Models\ClinicStaff;
use App\Models\Patient;
use Illuminate\Support\Facades\Log;

/**
 * The one seam every listener and scheduled job uses to raise a notification
 * (NOTIFICATION_SYSTEM_PLAN.md §3.1–§3.3).
 *
 * Callers say *what happened and to whom*; this decides which channels carry it
 * (from config, never from a caller), claims the deduplication row, and queues
 * the delivery. No caller names a channel, so moving a type to SMS later is a
 * config edit and nothing here or upstream changes (§7.2).
 *
 * Nothing is sent inline: every channel dispatches a queued job, so an HTTP
 * request that triggered a booking never waits on Firebase.
 */
class NotificationDispatcher
{
    public function __construct(private readonly NotificationLedger $ledger) {}

    /**
     * @param  array<string, string>  $data  Data-only FCM payload (§5.1) — ids and a type, no prose, no clinical detail.
     * @param  array{clinic_id: int, visit_id?: int|null}  $context
     */
    public function dispatch(
        NotificationType $type,
        Patient|ClinicStaff $recipient,
        string $dedupeKey,
        array $data,
        array $context,
    ): void {
        foreach ($type->channels() as $channel) {
            $notification = $this->ledger->claim($type, $recipient, $channel, $dedupeKey, $context);

            if ($notification === null) {
                // Already raised for this key — the dedupe rule doing its job.
                continue;
            }

            $this->queue($channel, (int) $notification->id, $type, $data);
        }
    }

    /**
     * @param  array<string, string>  $data
     */
    private function queue(NotificationChannel $channel, int $notificationId, NotificationType $type, array $data): void
    {
        if ($channel === NotificationChannel::Fcm) {
            SendFcmNotification::dispatch($notificationId, [...$data, 'type' => $type->value]);

            return;
        }

        // Reached only if config maps a type to a channel that has no
        // implementation — today that can only be `sms`, which is deferred
        // (§7.2). Logged rather than thrown: a misconfiguration must not take
        // down the domain action that triggered the notification.
        Log::warning('Notification channel has no implementation.', [
            'channel' => $channel->value,
            'notification_id' => $notificationId,
            'type' => $type->value,
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Models\Notification;
use App\Notifications\Channels\FcmChannel;
use App\Services\Notifications\DeviceTokenService;
use App\Services\Notifications\NotificationLedger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Delivers one already-claimed notification to every device its recipient has
 * registered (NOTIFICATION_SYSTEM_PLAN.md §3.4, §5.3).
 *
 * Queued, so no HTTP request ever waits on Firebase. Carries the notification's
 * id rather than the model, so a retry always reads current state — in
 * particular it cannot resurrect a row that has since been pruned.
 *
 * Nothing in this class logs patient names, phone numbers, attendee names or
 * clinical detail: log lines carry the notification id, its type and a short
 * failure code, which is enough to diagnose delivery without putting PHI in a
 * log aggregator.
 */
class SendFcmNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Widening gaps rather than a fixed delay: the failures worth retrying are
     * FCM rate limits and 5xx, and hammering either at a constant interval is
     * how a transient outage becomes a sustained one.
     *
     * @var list<int>
     */
    public array $backoff = [10, 60];

    /**
     * @param  array<string, string>  $data
     */
    public function __construct(
        public readonly int $notificationId,
        public readonly array $data,
    ) {}

    public function handle(
        FcmChannel $fcm,
        DeviceTokenService $deviceTokens,
        NotificationLedger $ledger,
    ): void {
        $notification = Notification::query()->find($this->notificationId);

        if ($notification === null) {
            // Pruned, or rolled back after this job was queued. Nothing to do.
            return;
        }

        $tokens = $deviceTokens->activeTokensFor($notification->recipient());

        if ($tokens === []) {
            // Not an error: the recipient simply has no registered device
            // (§5.3). Recorded so "why did they not get it" has an answer.
            $ledger->markFailed($notification, 'no_token');

            return;
        }

        $delivered = false;
        $lastFailure = 'unknown';
        $messageId = null;

        foreach ($tokens as $token) {
            $result = $fcm->send($token, $this->data);

            if ($result->tokenIsDead) {
                // §3.7 — a token FCM has permanently rejected is removed, so
                // the next notification does not attempt it again.
                $deviceTokens->forget($token);
            }

            if ($result->delivered) {
                $delivered = true;
                $messageId ??= $result->messageId;

                continue;
            }

            $lastFailure = $result->failureReason ?? 'unknown';
        }

        // Reaching one of a recipient's devices is delivery: a stale token on
        // an old handset must not mark a notification the patient actually
        // received as failed.
        if ($delivered) {
            $ledger->markSent($notification, $messageId);

            return;
        }

        $ledger->markFailed($notification, $lastFailure);

        Log::warning('Push notification was not delivered.', [
            'notification_id' => $notification->id,
            'purpose' => $notification->purpose->value,
            'failure_reason' => $lastFailure,
        ]);
    }
}

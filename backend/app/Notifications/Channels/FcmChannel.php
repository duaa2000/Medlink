<?php

namespace App\Notifications\Channels;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The only class that talks to Firebase (NOTIFICATION_SYSTEM_PLAN.md §3.2).
 *
 * Sends **data-only** messages (§5.1): the payload carries a type and a handful
 * of ids, never message prose and never clinical detail. Two reasons, and the
 * second is the important one — the client controls rendering and can localise,
 * and no patient information passes through Google's infrastructure or lands in
 * a notification tray on a lock screen.
 *
 * Never throws for a delivery failure. Every outcome comes back as an
 * FcmSendResult, because a device being unreachable is an expected state of the
 * world (§5.3), not an exception — and turning it into one would retry a
 * permanently dead token forever.
 */
class FcmChannel
{
    public function __construct(private readonly FcmAccessToken $accessToken) {}

    /**
     * Whether Firebase credentials are configured at all.
     *
     * Checked before sending so an unconfigured environment records a clear
     * `fcm_not_configured` against the notification instead of throwing on
     * every job and burning the queue's retries.
     */
    public function isConfigured(): bool
    {
        $projectId = (string) config('notifications.fcm.project_id', '');
        $credentials = (string) config('notifications.fcm.credentials', '');

        return $projectId !== '' && $credentials !== '' && is_readable($credentials);
    }

    /**
     * @param  array<string, string>  $data  Data-only payload; FCM requires every value to be a string.
     */
    public function send(string $token, array $data): FcmSendResult
    {
        if (! $this->isConfigured()) {
            return FcmSendResult::failed('fcm_not_configured');
        }

        try {
            $response = Http::withToken($this->accessToken->get())
                ->timeout((int) config('notifications.fcm.timeout', 10))
                ->post($this->endpoint(), [
                    'message' => [
                        'token' => $token,
                        'data' => $data,
                    ],
                ]);
        } catch (Throwable) {
            // The exception message is deliberately discarded rather than
            // logged: a transport error can carry the request URL and headers,
            // and the bearer token travels in those.
            return FcmSendResult::failed('transport_error');
        }

        if ($response->successful()) {
            $messageId = $response->json('name');

            return FcmSendResult::delivered(is_string($messageId) ? $messageId : null);
        }

        if ($this->indicatesDeadToken($response->status(), (string) $response->json('error.status', ''))) {
            return FcmSendResult::tokenRejected();
        }

        return FcmSendResult::failed('http_'.$response->status());
    }

    /**
     * FCM reports a token that will never work again as 404 UNREGISTERED (the
     * app was uninstalled) or 400 INVALID_ARGUMENT (the token is malformed).
     * Everything else — including 401, 429 and 5xx — is transient and must be
     * retried rather than costing the user their registration.
     */
    private function indicatesDeadToken(int $status, string $errorStatus): bool
    {
        return $status === 404
            || $errorStatus === 'UNREGISTERED'
            || ($status === 400 && $errorStatus === 'INVALID_ARGUMENT');
    }

    private function endpoint(): string
    {
        $projectId = (string) config('notifications.fcm.project_id');

        return "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
    }
}

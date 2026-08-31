<?php

namespace App\Notifications\Channels;

/**
 * The outcome of one attempt to deliver one message to one device token.
 *
 * `tokenIsDead` is separated from ordinary failure on purpose: it is the only
 * outcome that changes stored state beyond the notification row, because FCM
 * has told us the token will never work again and §3.7 says to delete it. A
 * transient network failure must never be mistaken for it.
 */
final class FcmSendResult
{
    private function __construct(
        public readonly bool $delivered,
        public readonly ?string $messageId,
        public readonly ?string $failureReason,
        public readonly bool $tokenIsDead,
    ) {}

    public static function delivered(?string $messageId): self
    {
        return new self(true, $messageId, null, false);
    }

    /**
     * @param  string  $reason  A short, non-PHI code such as `http_500` or
     *                          `transport_error` — never a provider body.
     */
    public static function failed(string $reason): self
    {
        return new self(false, null, $reason, false);
    }

    public static function tokenRejected(): self
    {
        return new self(false, null, 'token_invalid', true);
    }
}

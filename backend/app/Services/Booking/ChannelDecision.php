<?php

namespace App\Services\Booking;

use App\Enums\BookingChannel;
use App\Enums\ChannelRefusal;

/**
 * The outcome of classifying a booking into a channel.
 *
 * Either a channel, or a refusal saying why none applies. A refusal is an
 * ordinary business outcome the caller must report to a person — "the Daily
 * window has not opened yet" is information a patient needs — so it is
 * returned rather than thrown, and carries its reason rather than collapsing
 * to null.
 */
final class ChannelDecision
{
    private function __construct(
        public readonly ?BookingChannel $channel,
        public readonly ?ChannelRefusal $refusal,
    ) {}

    public static function advance(): self
    {
        return new self(BookingChannel::Advance, null);
    }

    public static function daily(): self
    {
        return new self(BookingChannel::Daily, null);
    }

    public static function refused(ChannelRefusal $refusal): self
    {
        return new self(null, $refusal);
    }

    public function isAllowed(): bool
    {
        return $this->channel !== null;
    }
}

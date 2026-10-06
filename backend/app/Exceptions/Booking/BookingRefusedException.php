<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Enums\ChannelRefusal;
use App\Enums\PlacementRefusal;
use App\Exceptions\DomainRuleException;

/**
 * A booking that cannot be created, and why.
 *
 * The reason decides the status, because the two families mean different things
 * to a client. A **capacity** refusal is a conflict with the session's current
 * state — retrying later may succeed as cancellations free room. A **window or
 * date** refusal says the request was wrong for this moment, and the client
 * should say when the window opens rather than invite a retry.
 */
final class BookingRefusedException extends DomainRuleException
{
    /**
     * Named `$refusalCode` rather than `$code`: Exception already declares a
     * `$code` property, and shadowing it is a fatal error rather than an
     * override.
     */
    private function __construct(
        string $message,
        array $details,
        private readonly ApiErrorCode $refusalCode,
    ) {
        parent::__construct($message, $details);
    }

    public static function channel(ChannelRefusal $refusal): self
    {
        $code = match ($refusal) {
            ChannelRefusal::NoAdvanceCapacityRemaining,
            ChannelRefusal::NoDailyCapacityRemaining => ApiErrorCode::CONFLICT,

            ChannelRefusal::SessionDateInPast,
            ChannelRefusal::DailyWindowNotYetOpen,
            ChannelRefusal::DailyWindowClosed => ApiErrorCode::VALIDATION_FAILED,
        };

        return new self(
            'تعذر إنشاء الحجز لهذه الجلسة.',
            ['reason' => $refusal->value],
            $code,
        );
    }

    public static function placement(PlacementRefusal $refusal): self
    {
        $code = match ($refusal) {
            // Spec §8.5: the gap is full. The employee must choose a different
            // position, so this is a bad request rather than a busy session.
            PlacementRefusal::GapFull => ApiErrorCode::VALIDATION_FAILED,

            PlacementRefusal::NoForwardPositionAvailable => ApiErrorCode::CONFLICT,

            // The caller's own input was already stale when submitted — a
            // validation-shaped refusal, not a state conflict.
            PlacementRefusal::RequestedTimeInPast => ApiErrorCode::REQUESTED_TIME_IN_PAST,

            PlacementRefusal::RequestedTimeBeforeSessionStart => ApiErrorCode::REQUESTED_TIME_BEFORE_SESSION_START,

            // The list the employee chose from was a snapshot and the session
            // has moved on since: a conflict with its current state.
            PlacementRefusal::ChosenPlaceUnavailable => ApiErrorCode::SLOT_NO_LONGER_AVAILABLE,
        };

        $message = match ($refusal) {
            PlacementRefusal::RequestedTimeBeforeSessionStart => 'لا يمكن حجز موعد في وقت يسبق بداية الدوام.',
            PlacementRefusal::ChosenPlaceUnavailable => 'لم يعد هذا الموعد متاحاً. حُدّثت القائمة، اختر وقتاً آخر.',
            default => 'تعذر تحديد موضع لهذا الحجز في الجلسة.',
        };

        return new self(
            $message,
            ['reason' => $refusal->value],
            $code,
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return $this->refusalCode;
    }
}

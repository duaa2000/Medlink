<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Services\Scheduling\PlacementResult;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8.4a (v7, proposed) — a staff-directed booking time that is
 * itself still in the future, but whose mapped position has fallen behind `now`
 * through accumulated schedule drift.
 *
 * Not a refusal, in the same shape as `OverCapacityConfirmationRequiredException`
 * and postponement's confirmation flow: the employee is shown the nearest real
 * alternative and the booking proceeds only once they explicitly confirm it —
 * never silently substituted, which is the pre-v7 defect this closes.
 */
final class ScheduleDriftConfirmationRequiredException extends DomainRuleException
{
    public static function forAlternative(PlacementResult $alternative, CarbonImmutable $alternativeNominalTime): self
    {
        return new self(
            'انقضى الوقت المطلوب فعلياً بسبب تأخر الجلسة. تم اقتراح أقرب موعد متاح.',
            [
                'proposed_alternative' => [
                    'position' => $alternative->position,
                    'queue_number' => $alternative->queueNumber,
                    'nominal_time' => $alternativeNominalTime->toIso8601String(),
                ],
            ],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::SCHEDULE_DRIFT_CONFIRMATION_REQUIRED;
    }
}

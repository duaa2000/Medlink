<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Services\Scheduling\PlacementResult;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8.4a (v7, proposed), applied to a same-day postponement's
 * `target_time` (single mode) or `shift_minutes`-derived time (group mode) —
 * the same case as `ScheduleDriftConfirmationRequiredException`, kept as its
 * own exception within the postponement family alongside
 * `PostponementConfirmationRequiredException` and `PostponeTimeInPastException`.
 */
final class PostponeScheduleDriftConfirmationRequiredException extends DomainRuleException
{
    public static function forAlternative(int $visitId, PlacementResult $alternative, CarbonImmutable $alternativeNominalTime): self
    {
        return new self(
            'انقضى الوقت المطلوب للتأجيل فعلياً بسبب تأخر الجلسة. تم اقتراح أقرب موعد متاح.',
            [
                'visit_id' => $visitId,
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
        return ApiErrorCode::POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED;
    }
}

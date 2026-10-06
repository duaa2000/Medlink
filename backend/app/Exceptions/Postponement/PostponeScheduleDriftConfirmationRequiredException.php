<?php

namespace App\Exceptions\Postponement;

use App\Enums\ApiErrorCode;
use App\Enums\PlacementAdjustment;
use App\Exceptions\DomainRuleException;
use App\Services\Scheduling\PlacementConfirmationPayload;
use App\Services\Scheduling\PlacementResult;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8.4–§8.5, applied to a same-day postponement's `target_time`
 * (single mode) or `shift_minutes`-derived time (group mode) — the same case as
 * `ScheduleDriftConfirmationRequiredException`, kept as its own exception
 * within the postponement family alongside `PostponementConfirmationRequiredException`
 * and `PostponeTimeInPastException`.
 */
final class PostponeScheduleDriftConfirmationRequiredException extends DomainRuleException
{
    /**
     * @param  list<PlacementAdjustment>  $adjustments
     */
    public static function forPlacement(
        int $visitId,
        array $adjustments,
        CarbonImmutable $shownTime,
        PlacementResult $placement,
        ?CarbonImmutable $requestedTime,
    ): self {
        return new self(
            PlacementConfirmationPayload::message($adjustments, $shownTime),
            ['visit_id' => $visitId]
                + PlacementConfirmationPayload::details($adjustments, $shownTime, $placement, $requestedTime),
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED;
    }
}

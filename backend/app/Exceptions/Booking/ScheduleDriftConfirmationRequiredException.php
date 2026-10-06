<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Enums\PlacementAdjustment;
use App\Exceptions\DomainRuleException;
use App\Services\Scheduling\PlacementConfirmationPayload;
use App\Services\Scheduling\PlacementResult;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8.4–§8.5 — a staff-directed placement that would differ from
 * what the employee asked for, awaiting an explicit decision.
 *
 * Not a refusal, in the same shape as `OverCapacityConfirmationRequiredException`
 * and postponement's confirmation flow: the employee is told exactly what will
 * happen and the booking proceeds only once they confirm it — never silently.
 *
 * The error code keeps its original name so existing clients keep working; it
 * now covers every kind of adjustment, listed in `details.adjustments`.
 */
final class ScheduleDriftConfirmationRequiredException extends DomainRuleException
{
    /**
     * @param  list<PlacementAdjustment>  $adjustments
     */
    public static function forPlacement(
        array $adjustments,
        CarbonImmutable $shownTime,
        PlacementResult $placement,
        ?CarbonImmutable $requestedTime,
    ): self {
        return new self(
            PlacementConfirmationPayload::message($adjustments, $shownTime),
            PlacementConfirmationPayload::details($adjustments, $shownTime, $placement, $requestedTime),
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::SCHEDULE_DRIFT_CONFIRMATION_REQUIRED;
    }
}

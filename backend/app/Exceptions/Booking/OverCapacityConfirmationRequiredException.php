<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;
use App\Services\Booking\CapacityAssessment;

/**
 * Scheduling Spec §18.4 — a staff booking that would exceed capacity, awaiting
 * an explicit decision.
 *
 * Not a refusal. The addition is never silently rejected for being over
 * capacity, and never silently accepted either: the employee is shown what will
 * happen and decides. Carrying both the current and resulting figures is what
 * lets the interface show Booking Policy §16's mandated warning without doing
 * arithmetic of its own.
 */
final class OverCapacityConfirmationRequiredException extends DomainRuleException
{
    public static function forAssessment(CapacityAssessment $assessment): self
    {
        return new self(
            'سيتجاوز هذا الحجز عدد المواعيد المخطط للدوام.',
            ['capacity' => $assessment->toArray()],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::OVER_CAPACITY_CONFIRMATION_REQUIRED;
    }
}

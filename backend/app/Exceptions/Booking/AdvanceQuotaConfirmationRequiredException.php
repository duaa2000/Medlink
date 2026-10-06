<?php

namespace App\Exceptions\Booking;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * Scheduling Spec §7.7, §18.1 — a staff booking that would take the Advance
 * count past the Advance quota, awaiting an explicit decision.
 *
 * Not a refusal and not a patient path: a patient is refused outright. The
 * booking stays Advance (the channel follows creation time, never the
 * creator), counts in `A`, and therefore shrinks Daily Capacity `C − A` by
 * one — which is exactly what the employee is shown before confirming.
 */
final class AdvanceQuotaConfirmationRequiredException extends DomainRuleException
{
    public static function forQuota(int $quota, int $advanceHeld, int $maxPatients): self
    {
        $dailyNow = max(0, $maxPatients - $advanceHeld);
        $dailyAfter = max(0, $maxPatients - ($advanceHeld + 1));

        return new self(
            "عدد الحجوزات المسبقة وصل إلى الحد المسموح ({$quota}). "
                .'سيبقى هذا الحجز مسبقاً وسيُحتسب منها، فتنقص المواعيد المتاحة للحجز في نفس اليوم '
                ."من {$dailyNow} إلى {$dailyAfter}. هل تريد المتابعة؟",
            [
                'advance_quota' => [
                    'quota' => $quota,
                    'advance_booked_now' => $advanceHeld,
                    'advance_booked_after' => $advanceHeld + 1,
                    'daily_capacity_now' => $dailyNow,
                    'daily_capacity_after' => $dailyAfter,
                ],
            ],
        );
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::ADVANCE_QUOTA_CONFIRMATION_REQUIRED;
    }
}

<?php

namespace App\Services\Scheduling;

use App\Enums\PlacementAdjustment;
use Carbon\CarbonImmutable;

/**
 * What a staff member is told before a placement that differs from their
 * request is applied (Scheduling Spec §8.4–§8.5).
 *
 * One place for the wording and the payload so a booking and a postponement
 * describe the same situation identically. The messages are written for a
 * clinic employee, not an engineer: "الدوام" rather than the session, and each
 * sentence says exactly what will happen on confirmation.
 */
final class PlacementConfirmationPayload
{
    /**
     * @param  list<PlacementAdjustment>  $adjustments
     */
    public static function message(array $adjustments, CarbonImmutable $shownTime): string
    {
        $time = $shownTime->format('H:i');

        $sentences = array_map(static fn (PlacementAdjustment $adjustment): string => match ($adjustment) {
            PlacementAdjustment::MovedToNextAvailable => 'الوقت المطلوب خارج مواعيد الدوام المتاحة، '
                ."وسيُحجز أقرب موعد متاح في الدوام الساعة {$time}.",
            PlacementAdjustment::ExtraAppointmentOnDuty => 'لا يوجد موعد متاح في الدوام، '
                .'وسيُضاف موعد إضافي على الدوام بعد آخر موعد حالي.',
            PlacementAdjustment::PlacedAfterOverlap => 'الوقت المطلوب يقع أثناء موعد آخر، '
                ."وسيُحجز هذا الموعد بعده في الساعة {$time}.",
            PlacementAdjustment::OutsideAdvanceWindow => 'هذا حجز مسبق ويقع بعد نهاية الدوام المخطط له، '
                .'وسيُضاف رغم ذلك.',
        }, $adjustments);

        return implode(' ', $sentences).' هل تريد المتابعة؟';
    }

    /**
     * @param  list<PlacementAdjustment>  $adjustments
     * @return array<string, mixed>
     */
    public static function details(
        array $adjustments,
        CarbonImmutable $shownTime,
        PlacementResult $placement,
        ?CarbonImmutable $requestedTime,
    ): array {
        return [
            'adjustments' => array_map(static fn (PlacementAdjustment $adjustment): string => $adjustment->value, $adjustments),
            // Echoed back as `confirmed_placement_time`: the confirmation is
            // valid only for the outcome the employee was actually shown.
            'placement_time' => $shownTime->toIso8601String(),
            'requested_time' => $requestedTime?->toIso8601String(),
            // Kept for clients written against the first drift confirmation.
            'proposed_alternative' => [
                'position' => $placement->position,
                'queue_number' => $placement->queueNumber,
                'nominal_time' => $shownTime->toIso8601String(),
            ],
        ];
    }
}

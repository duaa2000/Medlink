<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\NotificationPurpose;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A patient's own notification history row.
 *
 * NOTIFICATION_SYSTEM_PLAN.md §5.1: the dispatched FCM payload is data-only
 * and is never persisted — `notifications` records only that a notification
 * of a given purpose was requested and what became of it, not any title or
 * body text. `label` below is presentation copy derived from `purpose`, the
 * one piece of meaning the row actually carries; it is not stored anywhere.
 *
 * @mixin Notification
 */
class NotificationResource extends JsonResource
{
    /**
     * @var array<string, string>
     */
    private const PURPOSE_LABELS = [
        'booking_confirmation' => 'تأكيد حجز موعد',
        'reminder' => 'تذكير بالموعد',
        'confirmation_24h' => 'تذكير قبل الموعد بيوم',
        'queue_update' => 'تحديث حول دورك',
        'emergency_notice' => 'تنبيه عاجل من العيادة',
        'cancellation' => 'إلغاء موعد',
    ];

    public function toArray(Request $request): array
    {
        $purpose = $this->purpose instanceof NotificationPurpose ? $this->purpose->value : (string) $this->purpose;

        return [
            'id' => $this->id,
            'purpose' => $purpose,
            'label' => self::PURPOSE_LABELS[$purpose] ?? $purpose,
            'status' => $this->status?->value,
            'visit_id' => $this->visit_id,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'requested_at' => $this->requested_at?->toIso8601String(),
        ];
    }
}

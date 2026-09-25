<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\NotificationPurpose;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One notification history row, rendered for its own recipient.
 *
 * Shared by the patient and staff history endpoints. A row addresses exactly
 * one recipient — either a Patient or a ClinicStaff, never both
 * (App\Models\Notification::hasExactlyOneRecipient) — and each controller
 * scopes to the caller's own id, so one Resource serves both without leaking
 * anything across that boundary.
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
        'postponement' => 'تأجيل موعد',
        'schedule_template_change' => 'تغيير موعد من العيادة',
        // Staff-facing purposes (NOTIFICATION_SYSTEM_PLAN.md §2.2, S1–S4).
        // Without these four, a staff member's own history rendered raw enum
        // strings, since only the patient purposes were ever mapped.
        'staff_patient_cancelled' => 'مريض ألغى موعده',
        'staff_consultation_open' => 'معاينة لم تُغلق بعد',
        'staff_session_not_started' => 'لم يبدأ استقبال المواعيد',
        'staff_capacity_reached' => 'اكتملت السعة المخططة',
        'staff_postponement' => 'تأجيل موعد مريض',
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

<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\NotificationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The authenticated staff member's own notification history.
 *
 * Read-only, and scoped by the direct `clinic_staff_id` foreign key. A
 * notification row addresses exactly one recipient — either a Patient or a
 * ClinicStaff, never both (App\Models\Notification::hasExactlyOneRecipient) —
 * so scoping to the caller's own id is the whole of the authorization story,
 * exactly as Api\V1\Patient\NotificationController scopes on `patient_id`.
 * Filtering on `clinic_id` as well would be redundant: a staff member's id
 * already belongs to one clinic.
 *
 * NOTIFICATION_SYSTEM_PLAN.md §5.1: no title or body text is persisted, so
 * NotificationResource derives a label from `purpose`. The four staff-facing
 * purposes (S1-S4, §2.2) are the only ones that can appear here.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notifications = Notification::query()
            ->where('clinic_staff_id', $request->user()->id)
            ->orderByDesc('requested_at')
            ->paginate(
                perPage: (int) $request->integer('per_page', 20),
                page: (int) $request->integer('page', 1),
            );

        return ApiResponse::paginated($notifications, NotificationResource::class);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\NotificationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The authenticated patient's own notification history.
 *
 * Read-only and scoped by the direct `patient_id` foreign key — Notification
 * has no polymorphic recipient, so there is no cross-tenant surface here to
 * guard beyond "this row's patient_id is the caller's own id" (mirrors
 * VisitController::index's ownership scoping).
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notifications = Notification::query()
            ->where('patient_id', $request->user()->id)
            ->orderByDesc('requested_at')
            ->paginate(
                perPage: (int) $request->integer('per_page', 20),
                page: (int) $request->integer('page', 1),
            );

        return ApiResponse::paginated($notifications, NotificationResource::class);
    }
}

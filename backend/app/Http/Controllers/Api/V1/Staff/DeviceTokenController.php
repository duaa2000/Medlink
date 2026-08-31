<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Enums\DevicePlatform;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\StoreDeviceTokenRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Notifications\DeviceTokenService;
use Illuminate\Http\JsonResponse;

class DeviceTokenController extends Controller
{
    public function __construct(private readonly DeviceTokenService $deviceTokens) {}

    /**
     * Registers the calling staff member's FCM device token
     * (NOTIFICATION_SYSTEM_PLAN.md §3.5, §5.1).
     */
    public function store(StoreDeviceTokenRequest $request): JsonResponse
    {
        $this->deviceTokens->register(
            $request->user(),
            $request->string('token')->value(),
            DevicePlatform::from($request->string('platform')->value()),
        );

        return ApiResponse::success(null, 'تم تسجيل الجهاز لاستقبال الإشعارات.');
    }
}

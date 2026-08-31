<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Enums\DevicePlatform;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Patient\StoreDeviceTokenRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Notifications\DeviceTokenService;
use Illuminate\Http\JsonResponse;

class DeviceTokenController extends Controller
{
    public function __construct(private readonly DeviceTokenService $deviceTokens) {}

    /**
     * Registers the calling patient's FCM device token
     * (NOTIFICATION_SYSTEM_PLAN.md §3.5, §5.1).
     *
     * Safe to call on every app launch and on every token refresh: registration
     * is idempotent per token.
     */
    public function store(StoreDeviceTokenRequest $request): JsonResponse
    {
        $this->deviceTokens->register(
            $request->user(),
            $request->string('token')->value(),
            DevicePlatform::from($request->string('platform')->value()),
        );

        // The token is deliberately not echoed back: the client already has it,
        // and keeping it out of the response keeps it out of client-side logs
        // and proxy traces.
        return ApiResponse::success(null, 'تم تسجيل الجهاز لاستقبال الإشعارات.');
    }
}

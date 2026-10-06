<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\ListAvailableSlotsRequest;
use App\Http\Resources\Api\V1\AvailableSlotsResource;
use App\Http\Responses\ApiResponse;
use App\Models\SessionVisit;
use App\Services\Scheduling\AvailableSlotsService;
use Illuminate\Http\JsonResponse;

/**
 * The times a staff booking can take in a session (Scheduling Spec v12).
 *
 * Read-only. Authorization is the Form Request's; the decision of what to offer
 * belongs to `AvailableSlotsService`.
 */
class AvailableSlotsController extends Controller
{
    public function __construct(private readonly AvailableSlotsService $slots) {}

    public function __invoke(ListAvailableSlotsRequest $request, SessionVisit $sessionVisit): JsonResponse
    {
        return ApiResponse::success(
            new AvailableSlotsResource($this->slots->forSession($sessionVisit)),
        );
    }
}

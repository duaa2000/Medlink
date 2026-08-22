<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\UpdateClinicSettingsRequest;
use App\Http\Resources\Api\V1\StaffClinicSettingsResource;
use App\Http\Resources\Api\V1\StaffProfileResource;
use App\Http\Responses\ApiResponse;
use App\Models\Clinic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff profile and the full clinic booking configuration.
 *
 * The settings routes carry {clinic} in the path, which is the one place this
 * API accepts a tenant id from the client. It is descriptive only: ClinicPolicy
 * requires it to equal the caller's own clinic_id, so a different id is a 403
 * even when it exists. Authority always comes from the token, never the URL.
 */
class ClinicSettingsController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(
            new StaffProfileResource($request->user()->load(['clinic', 'doctor']))
        );
    }

    public function show(Clinic $clinic): JsonResponse
    {
        $this->authorize('view', $clinic);

        return ApiResponse::success(
            new StaffClinicSettingsResource($clinic->load(['doctor', 'governorate']))
        );
    }

    public function update(UpdateClinicSettingsRequest $request, Clinic $clinic): JsonResponse
    {
        $clinic->update($request->validated());

        return ApiResponse::success(
            new StaffClinicSettingsResource($clinic->fresh()->load(['doctor', 'governorate'])),
            'تم تحديث إعدادات العيادة.',
        );
    }
}

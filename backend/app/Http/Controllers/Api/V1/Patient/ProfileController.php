<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Patient\UpdateProfileRequest;
use App\Http\Resources\Api\V1\PatientResource;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(
            new PatientResource($request->user()->load('governorate'))
        );
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $patient = $request->user();
        $patient->update($request->validated());

        return ApiResponse::success(
            new PatientResource($patient->fresh()->load('governorate')),
            'تم تحديث البيانات بنجاح.',
        );
    }
}

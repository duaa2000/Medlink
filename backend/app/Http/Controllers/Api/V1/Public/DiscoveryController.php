<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Public\ListDoctorsRequest;
use App\Http\Resources\Api\V1\DoctorListResource;
use App\Http\Resources\Api\V1\DoctorProfileResource;
use App\Http\Resources\Api\V1\GovernorateResource;
use App\Http\Resources\Api\V1\SpecializationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\Specialization;
use App\Services\Discovery\DoctorDirectoryService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Public discovery: reference data, doctor search, and the consolidated doctor
 * profile. No authentication.
 */
class DiscoveryController extends Controller
{
    public function __construct(private readonly DoctorDirectoryService $directory) {}

    public function governorates(): JsonResponse
    {
        $governorates = Governorate::query()
            ->where('is_active', true)
            ->orderBy('name_ar')
            ->get();

        return ApiResponse::collection(GovernorateResource::collection($governorates));
    }

    public function specializations(): JsonResponse
    {
        $specializations = Specialization::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return ApiResponse::collection(SpecializationResource::collection($specializations));
    }

    public function doctors(ListDoctorsRequest $request): JsonResponse
    {
        return ApiResponse::paginated(
            $this->directory->searchDoctors($request->validated()),
            DoctorListResource::class,
        );
    }

    /**
     * The doctor plus every clinic they practise at, with public-only detail.
     *
     * Explicit binding rather than route-model binding so an inactive or
     * soft-deleted doctor is a 404 rather than a profile nobody can book at.
     */
    public function doctor(int $doctor): JsonResponse
    {
        $record = Doctor::query()
            ->where('status', 'active')
            // A doctor whose every clinic is unsubscribed has nowhere to book,
            // and is already hidden from the index. Returning an empty profile
            // here would be worse than a 404.
            ->whereHas('clinics', fn ($q) => $q->where('status', 'active'))
            ->with([
                'specialization',
                'clinics' => fn ($q) => $q->where('status', 'active')
                    ->with(['governorate', 'scheduleTemplates' => fn ($t) => $t->orderBy('start_time')]),
            ])
            ->find($doctor);

        if ($record === null) {
            throw new NotFoundHttpException;
        }

        return ApiResponse::success(new DoctorProfileResource($record));
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\ListClinicPatientsRequest;
use App\Http\Resources\Api\V1\ClinicPatientResource;
use App\Http\Resources\Api\V1\StaffVisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\ClinicPatient;
use App\Models\Visit;
use Illuminate\Http\JsonResponse;

/**
 * The clinic's own patient roster.
 *
 * `no_show_score` is never returned: it is reserved and entirely unused, and
 * Scheduling Spec §19 forbids it in any API response.
 */
class ClinicPatientController extends Controller
{
    public function index(ListClinicPatientsRequest $request): JsonResponse
    {
        $clinic = $request->user()->clinic;

        $this->authorize('viewAny', [ClinicPatient::class, $clinic]);

        $validated = $request->validated();

        $query = ClinicPatient::query()
            ->where('clinic_id', $clinic->id)
            ->with('patient')
            ->withCount('visits');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['q'])) {
            $term = '%'.addcslashes($validated['q'], '%_\\').'%';

            $query->whereHas(
                'patient',
                fn ($q) => $q->where('full_name', 'like', $term)->orWhere('phone', 'like', $term)
            );
        }

        return ApiResponse::paginated(
            $query->paginate(
                perPage: (int) ($validated['per_page'] ?? 15),
                page: (int) ($validated['page'] ?? 1),
            ),
            ClinicPatientResource::class,
        );
    }

    /**
     * One patient record, with their visit history at this clinic only.
     */
    public function show(ClinicPatient $clinicPatient): JsonResponse
    {
        $this->authorize('view', $clinicPatient);

        $clinicPatient->load('patient')->loadCount('visits');

        $history = Visit::query()
            ->where('clinic_patient_id', $clinicPatient->id)
            ->where('clinic_id', $clinicPatient->clinic_id)
            ->with(['clinicPatient.patient', 'bookedByStaff'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return ApiResponse::success([
            'patient' => new ClinicPatientResource($clinicPatient),
            'visits' => StaffVisitResource::collection($history),
        ]);
    }
}

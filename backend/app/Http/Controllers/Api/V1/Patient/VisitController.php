<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Patient\CancelVisitRequest;
use App\Http\Requests\Api\V1\Patient\ListVisitsRequest;
use App\Http\Requests\Api\V1\Patient\StoreVisitRequest;
use App\Http\Resources\Api\V1\VisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\Visit;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Visits\VisitStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class VisitController extends Controller
{
    public function __construct(
        private readonly VisitStatusService $visits,
        private readonly BookingService $booking,
    ) {}

    /**
     * Create a booking (Scheduling Spec §4).
     *
     * Thin by design: every rule — channel, capacity, placement, numbering —
     * lives in BookingService, under the session lock, so the Blade and API
     * surfaces cannot drift apart on any of them.
     */
    public function store(StoreVisitRequest $request): JsonResponse
    {
        $visit = $this->booking->create(new BookingRequest(
            sessionVisitId: (int) $request->integer('session_visit_id'),
            patient: $request->user(),
            attendeeName: $request->input('attendee_name'),
        ));

        return ApiResponse::created(
            new VisitResource($visit->fresh(['clinic.doctor', 'clinic.governorate', 'clinic.scheduleTemplates', 'sessionVisit'])),
            'تم تأكيد الحجز.',
        );
    }

    /**
     * The patient's own appointments.
     *
     * Scoped through the authenticated patient's clinic-patient records. No
     * patient id is accepted from the client and none is needed — there is no
     * parameter that could be tampered with to reach another patient's history.
     */
    public function index(ListVisitsRequest $request): JsonResponse
    {
        $patient = $request->user();
        $validated = $request->validated();

        $query = Visit::query()
            ->whereHas('clinicPatient', fn ($q) => $q->where('patient_id', $patient->id))
            ->with(['clinic.doctor', 'clinic.governorate', 'clinic.scheduleTemplates', 'sessionVisit'])
            // A raw join does not apply the session's soft-delete scope, so a
            // deleted session is excluded here explicitly (admin deletion).
            ->join('session_visits', fn ($join) => $join
                ->on('visits.session_visit_id', '=', 'session_visits.id')
                ->whereNull('session_visits.deleted_at'))
            ->select('visits.*')
            ->orderByDesc('session_visits.session_date')
            ->orderByDesc('session_visits.start_time');

        // Active appointments only. Completed, no-show and cancelled records are
        // history, and no history endpoint has been approved — so they are
        // excluded here rather than merely defaulted away, and the Form Request
        // rejects them as filter values too.
        $query->whereIn('visits.status', ListVisitsRequest::ACTIVE_STATUSES);

        // Translated from the patient-facing vocabulary: `late` filters on the
        // internal `deferred` enum, which patients never see.
        if ($request->internalStatus() !== null) {
            $query->where('visits.status', $request->internalStatus());
        }

        if (($validated['scope'] ?? null) === 'upcoming') {
            $query->whereDate('session_visits.session_date', '>=', Carbon::today()->toDateString());
        }

        if (($validated['scope'] ?? null) === 'past') {
            $query->whereDate('session_visits.session_date', '<', Carbon::today()->toDateString());
        }

        return ApiResponse::paginated(
            $query->paginate(
                perPage: (int) ($validated['per_page'] ?? 15),
                page: (int) ($validated['page'] ?? 1),
            ),
            VisitResource::class,
        );
    }

    public function show(Visit $visit): JsonResponse
    {
        $this->authorize('view', $visit);

        return ApiResponse::success(
            new VisitResource($visit->load(['clinic.doctor', 'clinic.governorate', 'clinic.scheduleTemplates', 'sessionVisit']))
        );
    }

    /**
     * Patient-initiated cancellation.
     *
     * Booking Policy §13/§14: cancelling before the appointment day frees
     * Advance capacity; cancelling on the day does not reopen it and leaves an
     * operational gap staff may fill. Either way nobody is renumbered and no
     * other patient is pulled forward (Scheduling Spec §11).
     */
    public function cancel(CancelVisitRequest $request, Visit $visit): JsonResponse
    {
        $now = Carbon::now();
        $onAppointmentDay = $this->visits->cancelledOnAppointmentDay($visit->load('sessionVisit'), $now);

        $cancelled = $this->visits->cancelByPatient($visit, $request->validated()['reason'] ?? null, $now);

        return ApiResponse::success([
            'id' => $cancelled->id,
            'status' => $cancelled->status,
            'cancellation_reason' => $cancelled->cancellation_reason,
            'cancelled_on_appointment_day' => $onAppointmentDay,
        ], 'تم إلغاء الموعد.');
    }
}

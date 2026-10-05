<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\CancelVisitRequest;
use App\Http\Requests\Api\V1\Staff\CorrectVisitIdentityRequest;
use App\Http\Requests\Api\V1\Staff\ExamineNowRequest;
use App\Http\Requests\Api\V1\Staff\UpdateVisitStatusRequest;
use App\Http\Resources\Api\V1\StaffVisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\Visit;
use App\Services\Visits\ExamineNowService;
use App\Services\Visits\VisitIdentityCorrectionService;
use App\Services\Visits\VisitStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class VisitController extends Controller
{
    public function __construct(
        private readonly VisitStatusService $visits,
        private readonly ExamineNowService $examination,
        private readonly VisitIdentityCorrectionService $identity,
    ) {}

    /**
     * Drive the queue as the clinic works through it.
     *
     * A status change never alters a queue number — this appointment's or
     * anyone else's (Scheduling Spec §3 rule 5).
     */
    public function updateStatus(UpdateVisitStatusRequest $request, Visit $visit): JsonResponse
    {
        $updated = $this->visits->updateStatus($visit, $request->validated()['status'], $request->user());

        return ApiResponse::success([
            'visit' => new StaffVisitResource($updated->load(['clinicPatient.patient', 'bookedByStaff'])),
            // The session completes itself once nothing is left to work, so the
            // client is told here rather than having to poll for it.
            'session' => $this->sessionState($updated),
        ], 'تم تحديث حالة الموعد.');
    }

    /**
     * Make this visit the session's current patient.
     *
     * Replaces the old "call" step: there is no intermediate status here.
     * Starting or resuming the session, ending the current patient and
     * releasing the place of a patient who goes ahead of others are all
     * decided, under one lock, by ExamineNowService.
     */
    public function examineNow(ExamineNowRequest $request, Visit $visit): JsonResponse
    {
        $validated = $request->validated();

        $updated = $this->examination->examine(
            $visit,
            $request->user(),
            confirmEndCurrent: (bool) ($validated['confirm_end_current'] ?? false),
            confirmSessionActivation: (bool) ($validated['confirm_session_activation'] ?? false),
        );

        return ApiResponse::success([
            'visit' => new StaffVisitResource($updated->load(['clinicPatient.patient', 'bookedByStaff'])),
            'session' => $this->sessionState($updated),
        ], 'بدأت معاينة المريض.');
    }

    /**
     * Staff cancellation. A reason is required so the action is attributable.
     */
    public function cancel(CancelVisitRequest $request, Visit $visit): JsonResponse
    {
        $now = Carbon::now();
        $onAppointmentDay = $this->visits->cancelledOnAppointmentDay($visit->load('sessionVisit'), $now);

        $cancelled = $this->visits->cancelByStaff(
            $visit,
            $request->user(),
            $request->validated()['cancellation_reason'],
            $now,
        );

        return ApiResponse::success([
            'id' => $cancelled->id,
            // The internal ordering key, as everywhere else in the staff API.
            // The number itself is released on cancellation (Spec §8.3.2).
            'internal_queue_number' => $cancelled->sort_key === null ? null : (int) $cancelled->sort_key,
            'queue_number' => $cancelled->queue_number,
            'status' => $cancelled->status,
            'cancellation_reason' => $cancelled->cancellation_reason,
            'cancelled_on_appointment_day' => $onAppointmentDay,
            // Cancelling the last outstanding appointment finishes the session.
            'session' => $this->sessionState($cancelled),
        ], 'تم إلغاء الموعد.');
    }

    /**
     * Correct a mistyped phone (and optionally the attendee name) on one
     * visit, from the appointments/queue screen.
     *
     * Never touches queue_number, sort_key, is_over_capacity, or Expected
     * Time — this is an identity correction, not a new booking or a
     * placement change, so the session's state is not reported here the way
     * updateStatus()/cancel() do.
     */
    public function correctIdentity(CorrectVisitIdentityRequest $request, Visit $visit): JsonResponse
    {
        $updated = $this->identity->correct(
            $visit,
            $request->validated()['phone'],
            $request->validated()['attendee_name'] ?? null,
            (bool) ($request->validated()['confirm_relink'] ?? false),
        );

        return ApiResponse::success([
            'visit' => new StaffVisitResource($updated->load(['clinicPatient.patient', 'bookedByStaff'])),
        ], 'تم تصحيح بيانات المريض.');
    }

    /**
     * The owning session's state after the write, so a client learns about an
     * automatic completion without a second request.
     *
     * Only the resulting status is reported — deliberately not a "did this call
     * complete it" flag, which would need threading a boolean up from the
     * service and would read identically to `status === 'completed'` anyway.
     * A client that sees `completed` here shows the session as finished.
     *
     * @return array{id: int, status: string}
     */
    private function sessionState(Visit $visit): array
    {
        $session = $visit->sessionVisit()->first();

        return [
            'id' => $session->id,
            'status' => $session->status,
        ];
    }
}

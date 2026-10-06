<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Staff\CancelSessionDayRequest;
use App\Http\Requests\Api\V1\Staff\ListSessionVisitsRequest;
use App\Http\Requests\Api\V1\Staff\PostponeSessionRequest;
use App\Http\Requests\Api\V1\Staff\StoreSessionVisitRequest;
use App\Http\Resources\Api\V1\SessionVisitResource;
use App\Http\Resources\Api\V1\StaffVisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Booking\PatientIdentityResolver;
use App\Services\Sessions\PostponementRequest;
use App\Services\Sessions\PostponementService;
use App\Services\Sessions\SessionCapacityCalculator;
use App\Services\Sessions\SessionLifecycleService;
use App\Services\Sessions\SessionProvisioner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SessionController extends Controller
{
    public function __construct(
        private readonly SessionCapacityCalculator $capacity,
        private readonly SessionLifecycleService $lifecycle,
        private readonly SessionProvisioner $provisioner,
        private readonly BookingService $booking,
        private readonly PatientIdentityResolver $identity,
        private readonly PostponementService $postponement,
    ) {}

    /**
     * The session for one date at the caller's own clinic.
     *
     * Replaces the previous `GET /sessions?date=` collection: staff work one day
     * at a time, so the useful answer is the session itself rather than a list
     * that always had to be unwrapped.
     *
     * The date is interpreted in the clinic's timezone, so a clinic east or west
     * of the server does not lose or gain a day at the boundary.
     *
     * **A templated day always answers, whether or not its row exists yet.**
     * Sessions are materialized on demand, so "no row" and "not scheduled" are
     * different answers: the first is a day staff must be able to open and add
     * walk-ins to, and 404 there would make a perfectly normal working day
     * unreachable. 404 now means only that the weekday carries no template.
     *
     * Materialization is limited to today and later. A past templated date with
     * no row is a day that never ran, and creating one now would fabricate a
     * session that never existed — so those still answer 404.
     *
     * NOTE: the schema permits more than one session per date — the unique index
     * is (clinic_id, session_date, start_time) — for clinics that run a morning
     * and an evening sitting. This endpoint returns the earliest by start_time.
     * A clinic with two sittings therefore needs the retained
     * `GET /sessions/{sessionVisit}` to reach the second one, which is why
     * materialization covers every sitting on the date rather than the earliest
     * alone: the later one would otherwise have nothing that could create it.
     */
    public function showByDate(Request $request, string $date): JsonResponse
    {
        $clinic = $request->user()->clinic;
        $timezone = $clinic->timezone ?: (string) config('app.timezone');
        $parsed = $this->parseDate($date, $timezone);

        // Materialize first, then read. Never *instead* of reading: an existing
        // session must surface even when no template covers its weekday any
        // more, which is the normal state of a day whose template was later
        // edited or deleted. Resolving through templates alone would make that
        // day — bookings and all — unreachable.
        if (! $this->isPast($parsed, $timezone)) {
            $this->provisioner->ensureSessionsForDate($clinic, $parsed);
        }

        $session = $this->earliestExistingSession($clinic, $parsed);

        if ($session === null) {
            throw new NotFoundHttpException;
        }

        // Belt and braces: the query is already clinic-scoped, but a single
        // resource read goes through the policy too, so one layer failing is not
        // a cross-tenant leak.
        $this->authorize('view', $session);

        return ApiResponse::success(
            new SessionVisitResource($session, $this->capacity->for($session))
        );
    }

    /**
     * A malformed date is a 422, distinct from the 404 that means "no session on
     * that date" — the client needs to tell a bad request from an empty day.
     */
    private function parseDate(string $date, string $timezone): Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $date, $timezone)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => ['The date must be in YYYY-MM-DD format.']]);
        }

        // Guards against '2026-13-45' being silently rolled forward.
        if ($parsed->toDateString() !== $date) {
            throw ValidationException::withMessages(['date' => ['The date must be in YYYY-MM-DD format.']]);
        }

        return $parsed;
    }

    private function isPast(Carbon $date, string $timezone): bool
    {
        return $date->toDateString() < Carbon::now($timezone)->toDateString();
    }

    private function earliestExistingSession(Clinic $clinic, Carbon $date): ?SessionVisit
    {
        return SessionVisit::query()
            ->where('clinic_id', $clinic->id)
            ->where('session_date', $date->toDateString())
            ->orderBy('start_time')
            ->first();
    }

    public function show(SessionVisit $sessionVisit): JsonResponse
    {
        $this->authorize('view', $sessionVisit);

        return ApiResponse::success(
            new SessionVisitResource($sessionVisit, $this->capacity->for($sessionVisit))
        );
    }

    /**
     * The session's patient bookings — the day's queue.
     *
     * Ordered by the **internal ordering key** ascending (`visits.sort_key`,
     * Scheduling Spec §8.2), with id as a deterministic tiebreak. Three things
     * about that:
     *
     *  - `booking_channel` is never part of the sort. There is one unified queue
     *    per session and the channel is classification only (Spec §3 rules 1-2).
     *  - Neither is `queue_number`. It is an identity, not a sort field (§12.7
     *    rule 7), and it is null for a staff insertion between two numbered
     *    appointments — which would sort such a patient to one end of the queue
     *    rather than into the position they actually hold.
     *  - Nor is `expected_time`, for the same reason (§12.7).
     *
     * Rows with no key sort last rather than first: `sort_key` is populated at
     * booking creation, so a null one can only be a pre-existing row, and
     * putting it ahead of today's queue would misrepresent the working order.
     *
     * Cancelled rows keep their key but not their number (Spec §8.3.2), so the
     * visible sequence may have gaps.
     */
    public function visits(ListSessionVisitsRequest $request, SessionVisit $sessionVisit): JsonResponse
    {
        $validated = $request->validated();
        $includeCancelled = filter_var($validated['include_cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $sessionVisit->loadMissing('clinic');

        $query = Visit::query()
            ->where('session_visit_id', $sessionVisit->id)
            ->with(['clinicPatient.patient', 'bookedByStaff'])
            // A patient examined out of turn has no position (Spec v11 §10):
            // listed after everyone who does, like a row with no key at all.
            ->orderByRaw('place_released_at IS NOT NULL')
            ->orderByRaw('sort_key IS NULL')
            ->orderBy('sort_key')
            ->orderBy('id');

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        } elseif (! $includeCancelled) {
            $query->where('status', '!=', 'cancelled');
        }

        $visits = $query->get();

        // $sessionVisit is already the fully-loaded session for every row in
        // this list (route model binding), so reuse it instead of letting
        // each StaffVisitResource -> ExpectedTimeResolver::forVisit() lazily
        // load its own `sessionVisit` (and, transitively, `clinic`) per row —
        // that would be a query per visit on the clinic's busiest screen.
        $visits->each(fn (Visit $visit) => $visit->setRelation('sessionVisit', $sessionVisit));

        // Additive: `items` keeps carrying every matched visit, in the same
        // order as before. `current_patient` is a convenience projection of
        // the one visit in `items` that is `in_progress` (there is never more
        // than one — VisitStatusService::examineNow() enforces it) so a client
        // can pin that card without re-deriving it by scanning the array.
        $current = $visits->firstWhere('status', 'in_progress');

        return ApiResponse::success([
            'session' => [
                'id' => $sessionVisit->id,
                'session_date' => $sessionVisit->session_date,
                'start_time' => substr((string) $sessionVisit->start_time, 0, 5),
                'end_time' => substr((string) $sessionVisit->end_time, 0, 5),
                'status' => $sessionVisit->status,
            ],
            'ordering' => 'internal_queue_number_asc',
            'current_patient' => $current !== null ? new StaffVisitResource($current) : null,
            'items' => StaffVisitResource::collection($visits),
            'counts' => $this->counts($sessionVisit),
        ]);
    }

    /**
     * Add a patient to a session (Scheduling Spec §9, user stories US-S14–S16).
     *
     * The phone resolves the patient: a known one is reused, an unknown one
     * creates an unverified record (Booking Policy §24). The entered name goes
     * on the booking, never onto the patient's account.
     */
    public function storeVisit(StoreSessionVisitRequest $request, SessionVisit $sessionVisit): JsonResponse
    {
        $patient = $this->identity->resolveByPhone(
            $request->string('phone')->toString(),
            $request->string('attendee_name')->toString(),
        );

        $requestedTime = $request->filled('requested_time')
            ? CarbonImmutable::parse(
                substr((string) $sessionVisit->session_date, 0, 10).' '.$request->string('requested_time'),
                $sessionVisit->clinic?->timezone ?: config('app.timezone'),
            )
            : null;

        $visit = $this->booking->create(new BookingRequest(
            sessionVisitId: (int) $sessionVisit->id,
            patient: $patient,
            attendeeName: $request->string('attendee_name')->toString(),
            bookedByStaff: $request->user(),
            requestedTime: $requestedTime,
            confirmOverCapacity: $request->boolean('confirm_over_capacity'),
            confirmScheduleDrift: $request->boolean('confirm_schedule_drift'),
            confirmAdvanceQuota: $request->boolean('confirm_advance_quota'),
            confirmedPlacementTime: $request->filled('confirmed_placement_time')
                ? CarbonImmutable::parse($request->string('confirmed_placement_time')->toString())
                : null,
            chosenSlotKey: $request->filled('slot_key') ? $request->integer('slot_key') : null,
        ));

        return ApiResponse::created(
            new StaffVisitResource($visit->fresh()),
            'تمت إضافة الموعد.',
        );
    }

    /**
     * Start Today's Appointment Session (Scheduling Spec §7.6).
     *
     * Returns 200 rather than 201 even on the first successful call: it is a
     * state transition on an existing session, not a creation. A repeat call
     * returns the same 200 with the unchanged state.
     */
    public function start(SessionVisit $sessionVisit): JsonResponse
    {
        $this->authorize('start', $sessionVisit);

        $started = $this->lifecycle->start($sessionVisit);

        // The full session payload rather than pause/resume's minimal one:
        // starting changes several derived fields at once - is_started,
        // delay_minutes and can_start - and the client needs the refreshed
        // session regardless. One session shape across the endpoints beats a
        // second hand-rolled array that can drift from the resource.
        return ApiResponse::success(
            new SessionVisitResource($started, $this->capacity->for($started)),
            'تم بدء الجلسة.',
        );
    }

    public function pause(SessionVisit $sessionVisit): JsonResponse
    {
        $this->authorize('pause', $sessionVisit);

        return $this->lifecycleResponse($this->lifecycle->pause($sessionVisit), 'تم إيقاف الجلسة مؤقتاً.');
    }

    public function resume(SessionVisit $sessionVisit): JsonResponse
    {
        $this->authorize('resume', $sessionVisit);

        return $this->lifecycleResponse($this->lifecycle->resume($sessionVisit), 'تم استئناف الجلسة.');
    }

    /**
     * Cancel the day. Patients are not moved anywhere — moving them is
     * postponement (§7.7), a separate endpoint.
     */
    public function cancelDay(CancelSessionDayRequest $request, SessionVisit $sessionVisit): JsonResponse
    {
        $result = $this->lifecycle->cancelDay(
            $sessionVisit,
            $request->user(),
            $request->validated()['reason'],
        );

        return ApiResponse::success([
            'session' => [
                'id' => $result['session']->id,
                'status' => $result['session']->status,
            ],
            'adjustment' => [
                'id' => $result['adjustment']->id,
                'action' => $result['adjustment']->action,
                'reason' => $result['adjustment']->reason,
                'occurred_at' => $result['adjustment']->occurred_at?->toIso8601String(),
            ],
            'cancelled_visits_count' => $result['cancelled_visits_count'],
        ], 'تم إلغاء دوام اليوم.');
    }

    /**
     * Postpone one appointment or a time range of them (STAFF_API_DOCS.md §7.7).
     *
     * 200 rather than 201 even though the different-day path creates
     * appointments: what the employee performed is an adjustment to an existing
     * session, and the created rows are its consequence rather than the
     * resource being addressed.
     *
     * Authorization is the FormRequest's, against the **source** session. The
     * target session named in the body is checked in the service, which is the
     * only layer that has it.
     */
    public function postpone(PostponeSessionRequest $request, SessionVisit $sessionVisit): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->postponement->postpone(new PostponementRequest(
            sourceSessionId: (int) $sessionVisit->id,
            mode: $validated['mode'],
            staff: $request->user(),
            visitId: isset($validated['visit_id']) ? (int) $validated['visit_id'] : null,
            fromTime: $validated['from_time'] ?? null,
            toTime: $validated['to_time'] ?? null,
            targetSessionId: isset($validated['target_session_id']) ? (int) $validated['target_session_id'] : null,
            targetTime: $validated['target_time'] ?? null,
            shiftMinutes: isset($validated['shift_minutes']) ? (int) $validated['shift_minutes'] : null,
            confirm: $request->boolean('confirm'),
            confirmOverCapacity: $request->boolean('confirm_over_capacity'),
            confirmScheduleDrift: $request->boolean('confirm_schedule_drift'),
            confirmAdvanceQuota: $request->boolean('confirm_advance_quota'),
            confirmedPlacementTime: $request->filled('confirmed_placement_time')
                ? CarbonImmutable::parse($request->string('confirmed_placement_time')->toString())
                : null,
        ));

        return ApiResponse::success([
            'session' => [
                'id' => $result['session']->id,
                'status' => $result['session']->status,
            ],
            'adjustment' => [
                'id' => $result['adjustment']->id,
                'action' => $result['adjustment']->action,
                'occurred_at' => $result['adjustment']->occurred_at?->toIso8601String(),
            ],
            'affected_count' => count($result['affected']),
            'affected' => $result['affected'],
        ], 'تم تأجيل المواعيد.');
    }

    private function lifecycleResponse(SessionVisit $session, string $message): JsonResponse
    {
        return ApiResponse::success([
            'id' => $session->id,
            'status' => $session->status,
            'updated_at' => $session->updated_at?->toIso8601String(),
        ], $message);
    }

    /**
     * @return array<string, int>
     */
    private function counts(SessionVisit $session): array
    {
        $byStatus = Visit::query()
            ->where('session_visit_id', $session->id)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statuses = ['booked', 'called', 'in_progress', 'completed', 'no_show', 'cancelled', 'deferred'];

        $counts = ['total' => (int) $byStatus->sum()];

        foreach ($statuses as $status) {
            $counts[$status] = (int) ($byStatus[$status] ?? 0);
        }

        return $counts;
    }
}

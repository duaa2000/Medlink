<?php

namespace App\Services\Sessions;

use App\Enums\BookingChannel;
use App\Enums\PlacementRoute;
use App\Enums\VisitStatus;
use App\Events\VisitPostponed;
use App\Exceptions\Booking\BookingRefusedException;
use App\Exceptions\Booking\SessionNotActiveException;
use App\Exceptions\Postponement\PostponementConfirmationRequiredException;
use App\Exceptions\Postponement\PostponeScheduleDriftConfirmationRequiredException;
use App\Exceptions\Postponement\PostponeTimeInPastException;
use App\Exceptions\Postponement\PostponeWouldMoveEarlierException;
use App\Exceptions\Postponement\VisitAlreadyFinishedException;
use App\Models\AdjustmentAffectedVisit;
use App\Models\SessionAdjustment;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Booking\BookingRequest;
use App\Services\Booking\BookingService;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Scheduling\ExpectedTimeCalculator;
use App\Services\Scheduling\ExpectedTimeResolver;
use App\Services\Scheduling\PlacementResult;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use App\Services\Scheduling\SessionPlacementBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Scheduling Spec §11a — move appointments later, the same day or another one.
 *
 * **No appointment's position ever moves.** Both paths work the same way: the
 * original row is **cancelled in place**, keeping its internal ordering key,
 * and a second row takes the new position. That single decision is what makes
 * the never-earlier rule hold without storing anything (§12.4, §12.6):
 *
 *  - The key the patient vacates stays in the session's ordered keys, so every
 *    appointment behind it keeps its rank and its published time (§13). Moving
 *    the row instead would delete a rank from the middle of the list and pull
 *    everyone after it *earlier* — the one outcome §11a.4 forbids outright.
 *  - Nobody else is renumbered or re-keyed, because nothing else is touched.
 *
 * **A postponed patient always receives a new `queue_number`** — same day or
 * not. Spec §11a.1 originally kept the number for a same-day move, which cannot
 * be honoured: the vacated row must keep its number to keep reserving it
 * (§11), and two live rows cannot hold one number. Unifying the rule also
 * removes an asymmetry that was never load-bearing — a different-day
 * postponement always issued a new number anyway. Nothing is taken from the
 * patient silently: postponement requires explicit confirmation (§11a.4).
 *
 * **What each path preserves differs, and deliberately so.** A different-day
 * move is a genuine new booking in another session, so §11a.2(b) subjects it to
 * that session's capacity, channel and placement rules — `BookingService` does
 * the work, unchanged. A same-day move is the same appointment in the same
 * session, so its `booking_channel` and its `is_over_capacity` snapshot are
 * **carried across untouched**: recomputing the channel would reclassify an
 * Advance patient as Daily merely for being postponed, and recomputing the
 * snapshot would retroactively mark someone over capacity who never was
 * (§18.3). Capacity is not re-checked either — the patient is already counted
 * in the session, and moving them adds nobody.
 */
class PostponementService
{
    public function __construct(
        private readonly BookingService $booking,
        private readonly SessionPlacementBuilder $placements,
        private readonly PositionClaimService $claim,
        private readonly SessionSchedule $schedule,
        private readonly ExpectedTimeCalculator $calculator,
        private readonly RealtimeNotifier $realtime,
    ) {}

    /**
     * @return array{
     *     session: SessionVisit,
     *     adjustment: SessionAdjustment,
     *     affected: list<array<string, mixed>>,
     * }
     */
    public function postpone(PostponementRequest $request, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $before = $this->realtime->snapshotExpectedTimes($request->sourceSessionId);

        $outcome = DB::transaction(function () use ($request, $now) {
            [$source, $target] = $this->lockSessions($request);

            $this->assertPostponable($source, 'postpone');

            if ($request->isDifferentDay()) {
                $this->assertPostponable($target, 'postpone_target');
                $this->assertTargetIsLater($source, $target);
            }

            $visits = $this->selectVisits($source, $request);

            // Taken before anything is written. A group's second appointment
            // must be compared against the time it was published at, not
            // against a value the first move has already shifted.
            $published = $this->publishedTimesFor($visits);

            $adjustment = $this->recordAdjustment($request, $source, $target);

            $affected = [];

            foreach ($visits as $visit) {
                $wasPublishedAt = $published[(int) $visit->id] ?? null;

                $affected[] = $request->isDifferentDay()
                    ? $this->moveToAnotherDay($visit, $target, $request, $adjustment, $wasPublishedAt, $now)
                    : $this->moveWithinTheDay($visit, $source, $request, $adjustment, $wasPublishedAt, $now);
            }

            $result = [
                'session' => $source->fresh(),
                'adjustment' => $adjustment,
                'affected' => $affected,
            ];

            if (! $request->confirm) {
                // Everything above really happened; throwing here rolls it all
                // back. The employee is therefore shown the actual outcome
                // rather than a parallel estimate of it (§11a.4), and the
                // request is replayed in full on confirmation — recomputed
                // under a fresh lock, so a session that changed meanwhile is
                // seen as it now is.
                throw PostponementConfirmationRequiredException::forPreview([
                    'mode' => $request->mode,
                    'same_day' => ! $request->isDifferentDay(),
                    'affected_count' => count($affected),
                    'visits' => $affected,
                ]);
            }

            return $result;
        });

        $this->publish($outcome, $before, $request);

        return $outcome;
    }

    /**
     * The session or sessions this request touches, locked.
     *
     * A same-day postponement returns the same session twice rather than
     * special-casing every caller: there is one session, and it is both the
     * source and the destination.
     *
     * When two are involved they are locked in ascending id order. That is not
     * cosmetic — two staff postponing between the same pair of days in opposite
     * directions would deadlock if each locked "its own" session first.
     *
     * @return array{SessionVisit, SessionVisit}
     */
    private function lockSessions(PostponementRequest $request): array
    {
        if (! $request->isDifferentDay()) {
            $source = SessionVisit::query()->lockForUpdate()->find($request->sourceSessionId);

            if ($source === null) {
                throw new NotFoundHttpException('الجلسة المطلوبة غير موجودة.');
            }

            return [$source, $source];
        }

        $ids = [$request->sourceSessionId, (int) $request->targetSessionId];
        sort($ids);

        $locked = SessionVisit::query()
            ->lockForUpdate()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $source = $locked->get($request->sourceSessionId);
        $target = $locked->get((int) $request->targetSessionId);

        if ($source === null || $target === null) {
            throw new NotFoundHttpException('الجلسة المطلوبة غير موجودة.');
        }

        // The policy authorized the *source* session, which is the route's
        // model. The target arrives in the request body and nothing has
        // vouched for it, so its clinic is checked here rather than assumed —
        // otherwise a valid id from another clinic would be a cross-tenant
        // write (CLAUDE.md §9).
        if ((int) $source->clinic_id !== (int) $target->clinic_id) {
            throw new NotFoundHttpException('الجلسة المطلوبة غير موجودة.');
        }

        return [$source, $target];
    }

    /**
     * §11a.3 rejection 2. A `paused` session is deliberately not rejected as a
     * source — pausing intake is not the same as ending the day, and a patient
     * already in the queue can still be moved later within it.
     */
    private function assertPostponable(SessionVisit $session, string $action): void
    {
        if (in_array($session->status, ['cancelled', 'completed'], true)) {
            throw SessionNotActiveException::forStatus($session->status, $action);
        }
    }

    /**
     * Postponement moves an appointment **later** (§11a). A target session that
     * starts before the source is refused here rather than being caught later
     * by the per-appointment never-earlier check, so the employee gets the
     * reason that matches what they did.
     */
    private function assertTargetIsLater(SessionVisit $source, SessionVisit $target): void
    {
        $sourceStart = $this->plannedStartOf($source);
        $targetStart = $this->plannedStartOf($target);

        if ($targetStart->greaterThan($sourceStart)) {
            return;
        }

        throw PostponeWouldMoveEarlierException::forVisit(
            0,
            $sourceStart->toIso8601String(),
            $targetStart->toIso8601String(),
        );
    }

    /**
     * The appointments this request selects, in queue order.
     *
     * A group is selected by the Expected Time the employee sees on screen, not
     * by a stored time — there is no stored appointment time (§20.2 F5), and
     * selecting by anything else would mean the range on the screen and the
     * range in the request disagree.
     *
     * @return list<Visit>
     */
    private function selectVisits(SessionVisit $source, PostponementRequest $request): array
    {
        $resolver = $this->freshResolver();

        $candidates = Visit::query()
            ->where('session_visit_id', $source->id)
            ->when(
                ! $request->isGroup(),
                fn ($query) => $query->where('id', $request->visitId),
                fn ($query) => $query->whereIn('status', VisitStatus::nonTerminal()),
            )
            ->with(['sessionVisit.clinic', 'clinicPatient.patient'])
            ->orderBy('sort_key')
            ->get();

        if (! $request->isGroup()) {
            $visit = $candidates->first();

            if ($visit === null) {
                throw new NotFoundHttpException('الموعد المطلوب غير موجود في هذه الجلسة.');
            }

            $this->assertMovable($visit);

            return [$visit];
        }

        $from = $this->timeInSession($source, (string) $request->fromTime);
        $to = $request->toTime === null ? null : $this->timeInSession($source, $request->toTime);

        $selected = [];

        foreach ($candidates as $visit) {
            $expected = $resolver->forVisit($visit);

            if ($expected === null || $expected->lessThan($from)) {
                continue;
            }

            if ($to !== null && $expected->greaterThan($to)) {
                continue;
            }

            $this->assertMovable($visit);
            $selected[] = $visit;
        }

        if ($selected === []) {
            throw new NotFoundHttpException('لا توجد مواعيد ضمن النطاق الزمني المحدد.');
        }

        return $selected;
    }

    /** §11a.3 rejection 3. */
    private function assertMovable(Visit $visit): void
    {
        if (in_array($visit->status, VisitStatus::terminal(), true)) {
            throw VisitAlreadyFinishedException::forVisit((int) $visit->id, (string) $visit->status);
        }
    }

    /**
     * @param  list<Visit>  $visits
     * @return array<int, ?CarbonImmutable>
     */
    private function publishedTimesFor(array $visits): array
    {
        $resolver = $this->freshResolver();
        $times = [];

        foreach ($visits as $visit) {
            $times[(int) $visit->id] = $resolver->forVisit($visit);
        }

        return $times;
    }

    /**
     * §19 — when and what, never who. `session_adjustments` carries no actor
     * column and none is added.
     */
    private function recordAdjustment(
        PostponementRequest $request,
        SessionVisit $source,
        SessionVisit $target,
    ): SessionAdjustment {
        return SessionAdjustment::query()->create([
            'session_visit_id' => $source->id,
            'action' => $request->adjustmentAction(),
            'new_date' => substr((string) $target->session_date, 0, 10),
            // A group shifted within the day has no single new time — one
            // offset is applied to each appointment's own time — so the column
            // stays null rather than holding a value that is true of nobody.
            'new_time' => $request->isDifferentDay() ? $target->start_time : $request->targetTime,
            'occurred_at' => now(),
        ]);
    }

    /**
     * §11a.2(b) — cancelled here, re-booked there as an ordinary booking, so
     * the target's capacity, channel and placement rules all apply.
     *
     * @return array<string, mixed>
     */
    private function moveToAnotherDay(
        Visit $visit,
        SessionVisit $target,
        PostponementRequest $request,
        SessionAdjustment $adjustment,
        ?CarbonImmutable $publishedAt,
        CarbonImmutable $now,
    ): array {
        $patient = $visit->clinicPatient?->patient;

        if ($patient === null) {
            throw new NotFoundHttpException('تعذر تحديد المريض صاحب الموعد.');
        }

        $this->vacate($visit);

        $created = $this->booking->create(new BookingRequest(
            sessionVisitId: (int) $target->id,
            patient: $patient,
            attendeeName: $visit->attendee_name ?? $patient->full_name,
            bookedByStaff: $request->staff,
            requestedTime: $request->targetTime === null
                ? null
                : $this->timeInSession($target, $request->targetTime),
            confirmOverCapacity: $request->confirmOverCapacity,
        ), $now);

        return $this->record($visit, $created, $target, $adjustment, $publishedAt);
    }

    /**
     * §11a.1 — later within the same session.
     *
     * Not routed through BookingService, and not for want of reuse: three of
     * that service's rules are wrong here. The channel must not be recomputed,
     * the capacity snapshot must not be recomputed, and capacity must not be
     * re-checked at all — the patient is already in this session and moving
     * them adds nobody to it. What *is* reused is the part that matters: the
     * placement decision, which PositionClaimService remains the only owner of.
     *
     * @return array<string, mixed>
     */
    private function moveWithinTheDay(
        Visit $visit,
        SessionVisit $session,
        PostponementRequest $request,
        SessionAdjustment $adjustment,
        ?CarbonImmutable $publishedAt,
        CarbonImmutable $now,
    ): array {
        $requestedTime = $request->isGroup()
            ? $publishedAt?->addMinutes((int) $request->shiftMinutes)
            : $this->timeInSession($session, (string) $request->targetTime);

        $this->assertRequestedTimeNotInPast($visit, $requestedTime, $now);

        // Vacated first, so the key it leaves behind is already among the
        // claimed keys when the new position is chosen. The appointment
        // therefore cannot be handed back its own slot, and nobody else can
        // take it either.
        $this->vacate($visit);

        $sessionPlacement = $this->placements->forSession($session->fresh());

        $placement = $this->claim->claim(
            $sessionPlacement,
            $now,
            $requestedTime,
            // §9, §8.3.1: a clinic employee may place a patient past the end of
            // the map — "postpone them to the end of the day" is exactly that.
            mayExtendBeyondMap: true,
            // The appointment keeps its channel across a same-day move, so it
            // is re-placed under the same labelling rule it was first placed
            // under — not reclassified for having been postponed.
            channel: BookingChannel::from((string) $visit->booking_channel),
            confirmProposedAlternative: $request->confirmScheduleDrift,
        );

        if ($placement->needsConfirmation()) {
            throw PostponeScheduleDriftConfirmationRequiredException::forAlternative(
                (int) $visit->id,
                $placement->proposedAlternative,
                $sessionPlacement->nominalTimeFor($placement->proposedAlternative->position),
            );
        }

        if (! $placement->isPlaced()) {
            throw BookingRefusedException::placement($placement->refusal);
        }

        $created = Visit::query()->create([
            'clinic_id' => $visit->clinic_id,
            'session_visit_id' => $session->id,
            'clinic_patient_id' => $visit->clinic_patient_id,
            'queue_number' => $placement->queueNumber,
            'sort_key' => $placement->sortKey,
            'status' => VisitStatus::Booked->value,
            // §11a.1's own gap this proposal surfaced: the replacement row
            // is a real event happening now, and must record it as such —
            // §12.2b's exclusion of Δ from this rank's own nominal already
            // makes `booked_at` irrelevant to Expected Time, but other
            // reporting (§19-adjacent) should not see an appointment "booked"
            // before the postponement that actually created it.
            'booked_at' => $now,
            // ->utc() — see BookingService::create()'s identical note: the
            // one persisted timestamp in this codebase built from a
            // clinic-timezone-aware Carbon instance, so it is the one that
            // must be normalized explicitly before Eloquent writes it.
            'requested_slot_time' => $this->requestedSlotTimeFor($session, $sessionPlacement, $requestedTime, $placement)?->utc(),
            'booked_by_staff_id' => $visit->booked_by_staff_id,
            'attendee_name' => $visit->attendee_name,
            'attendee_name_normalized' => $visit->attendee_name_normalized,
            // Carried across, never recomputed — see the class docblock.
            'booking_channel' => $visit->booking_channel,
            'is_over_capacity' => $visit->is_over_capacity,
        ]);

        return $this->record($visit, $created, $session, $adjustment, $publishedAt);
    }

    /**
     * Spec §12.2b — same rule and same reasoning as
     * `BookingService::requestedSlotTimeFor()`: a directed slot claim's
     * baseline snaps to the claimed position's own grid time, a gap
     * insertion's is the literal requested time as typed (subject to
     * Decision B's same-gap spacing), and any other route (the requested
     * time fell outside the session and the forward search took over) gets
     * none — it is a route c placement in substance.
     */
    private function requestedSlotTimeFor(
        SessionVisit $session,
        SessionPlacement $sessionPlacement,
        ?CarbonImmutable $requestedTime,
        PlacementResult $placement,
    ): ?CarbonImmutable {
        if ($requestedTime === null) {
            return null;
        }

        return match ($placement->route) {
            PlacementRoute::DirectedSlotClaim => $sessionPlacement->nominalTimeFor((int) $placement->position),
            PlacementRoute::GapInsertion => $this->claim->resolveGapInsertionTime(
                $requestedTime,
                $this->existingGapSiblingTimes($session, (int) $placement->sortKey),
                $session->consultationDurationMinutes(),
            ),
            default => null,
        };
    }

    /**
     * @return list<CarbonImmutable>
     */
    private function existingGapSiblingTimes(SessionVisit $session, int $sortKey): array
    {
        $low = intdiv($sortKey, SessionPlacement::KEY_STEP) * SessionPlacement::KEY_STEP;
        $high = $low + SessionPlacement::KEY_STEP;

        // ->get()->pluck() (Collection::pluck), never Builder::pluck() —
        // same reasoning as BookingService::existingGapSiblingTimes().
        return Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('requested_slot_time')
            ->whereBetween('sort_key', [$low + 1, $high - 1])
            ->get(['requested_slot_time'])
            ->pluck('requested_slot_time')
            ->map(static fn ($time): CarbonImmutable => CarbonImmutable::parse($time))
            ->all();
    }

    /**
     * Cancel an appointment so that it keeps its place in the ordering.
     *
     * A status change, never a soft delete. A soft-deleted row drops out of the
     * session's ordered keys, which would hand its slot back to the queue and
     * pull everyone behind it earlier — the exact failure this design exists to
     * avoid. Its `queue_number` is kept for the same reason (§11).
     */
    private function vacate(Visit $visit): void
    {
        $visit->update([
            'status' => VisitStatus::Cancelled->value,
            'cancellation_reason' => 'postponed',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function record(
        Visit $source,
        Visit $created,
        SessionVisit $destination,
        SessionAdjustment $adjustment,
        ?CarbonImmutable $publishedAt,
    ): array {
        $newExpectedTime = $this->freshResolver()->forVisit($created->fresh(['sessionVisit.clinic']));

        $this->assertNotEarlier($source, $publishedAt, $newExpectedTime);

        // The two nullable columns that have waited for this feature since the
        // table was created (Spec §20.4): where the appointment went, and the
        // number it took there.
        AdjustmentAffectedVisit::query()->create([
            'session_adjustment_id' => $adjustment->id,
            'visit_id' => $source->id,
            'new_queue_number' => $created->queue_number,
            'new_session_visit_id' => $destination->id,
        ]);

        return [
            'visit_id' => (int) $created->id,
            'source_visit_id' => (int) $source->id,
            'source_status' => VisitStatus::Cancelled->value,
            'session_visit_id' => (int) $destination->id,
            'position' => $this->positionOf($created),
            'queue_number' => $created->queue_number,
            'expected_time' => $newExpectedTime?->toIso8601String(),
            'previous_expected_time' => $publishedAt?->toIso8601String(),
        ];
    }

    /**
     * Scheduling Spec §8.4 corollary — a same-day explicit time that has
     * already elapsed is refused outright rather than silently redirected.
     * Applies to both single mode's `target_time` and group mode's
     * `shift_minutes`-derived time: either way the employee named a specific
     * outcome, and confirming a different one without their knowledge is
     * exactly what §11a.4 already forbids for every other rejection here.
     */
    private function assertRequestedTimeNotInPast(Visit $visit, ?CarbonImmutable $requestedTime, CarbonImmutable $now): void
    {
        if ($requestedTime === null || ! $requestedTime->lessThan($now)) {
            return;
        }

        throw PostponeTimeInPastException::forVisit(
            (int) $visit->id,
            $requestedTime->toIso8601String(),
            $now->toIso8601String(),
        );
    }

    /** §11a.3 rejection 1, per appointment. */
    private function assertNotEarlier(Visit $visit, ?CarbonImmutable $published, ?CarbonImmutable $proposed): void
    {
        if ($published === null || $proposed === null || ! $proposed->lessThan($published)) {
            return;
        }

        throw PostponeWouldMoveEarlierException::forVisit(
            (int) $visit->id,
            $published->toIso8601String(),
            $proposed->toIso8601String(),
        );
    }

    /**
     * A canonical key is `position × 1000` (§8.2); anything else is a gap
     * insertion, which has no position of its own and no number either.
     */
    private function positionOf(Visit $visit): ?int
    {
        $key = $visit->sort_key;

        if ($key === null || (int) $key % SessionPlacement::KEY_STEP !== 0) {
            return null;
        }

        return intdiv((int) $key, SessionPlacement::KEY_STEP);
    }

    private function plannedStartOf(SessionVisit $session): CarbonImmutable
    {
        return $this->schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $session->clinic?->timezone,
        );
    }

    private function timeInSession(SessionVisit $session, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse(
            substr((string) $session->session_date, 0, 10).' '.$time,
            $session->clinic?->timezone ?: config('app.timezone'),
        );
    }

    /**
     * A new resolver per read, never the container's request-scoped one, which
     * memoises a session's ordering — and this service reads that ordering
     * either side of a mutation within one request. Same reasoning as
     * RealtimeNotifier::freshExpectedTimeResolver().
     */
    private function freshResolver(): ExpectedTimeResolver
    {
        return new ExpectedTimeResolver($this->calculator, $this->schedule);
    }

    /**
     * STAFF_API_DOCS.md §7.7, STAFF_SSE_DOCS.md §7.1 — one `postponed` event
     * per moved appointment, then one recalculation event for the rest.
     *
     * Outside the transaction rather than in a DB::afterCommit() callback
     * because the unconfirmed path deliberately rolls back: registering the
     * callbacks inside would be harmless but would put the publish decision
     * somewhere the rollback makes invisible. Here, a rollback simply never
     * reaches this line.
     *
     * @param  array{session: SessionVisit, adjustment: SessionAdjustment, affected: list<array<string, mixed>>}  $outcome
     * @param  array<int, array{patient_id: int, expected_time: ?string}>  $before
     */
    private function publish(array $outcome, array $before, PostponementRequest $request): void
    {
        // The transient SSE payload names the actor because every visit.changed
        // does; §19 concerns what is *persisted*, and nothing about who
        // postponed reaches the database.
        $actor = ['type' => 'staff', 'id' => (int) $request->staff->id];

        foreach ($outcome['affected'] as $entry) {
            $source = Visit::query()->with('clinicPatient')->find($entry['source_visit_id']);

            if ($source !== null) {
                $this->realtime->visitChanged($source, 'postponed', $actor);
            }

            // clinicPatient.patient and clinic.doctor: not needed for the SSE
            // call below (which only reads clinicPatient), but SendPostponementNotice
            // (NOTIFICATION_SYSTEM_PLAN.md §2 P9/S5) reads the patient and the
            // doctor's name, and one eager-loaded fetch here serves both uses.
            $created = Visit::query()
                ->with(['clinicPatient.patient', 'clinic.doctor'])
                ->find($entry['visit_id']);

            // The different-day path creates its appointment through
            // BookingService, which announces it itself. The same-day path
            // creates the row directly, so without this the new appointment
            // would exist with nothing on the stream to say so — clients would
            // see a patient vanish and never reappear.
            if (! $request->isDifferentDay() && $created !== null) {
                $this->realtime->visitChanged($created, 'booked', $actor);
            }

            // P9/S5 — one postponement notice per moved appointment, same-day
            // or not; the payload's is_different_day flag is what tells the
            // two apart, not a separate event.
            if ($source !== null && $created !== null) {
                event(new VisitPostponed($source, $created, $request->isDifferentDay(), $entry['expected_time']));
            }
        }

        $this->realtime->queueMayHaveShifted($outcome['session'], $before);
    }
}

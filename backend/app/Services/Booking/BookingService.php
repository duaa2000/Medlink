<?php

namespace App\Services\Booking;

use App\Enums\BookingChannel;
use App\Enums\ChannelRefusal;
use App\Enums\PlacementRefusal;
use App\Enums\SessionDay;
use App\Events\CapacityThresholdReached;
use App\Exceptions\Booking\AdvanceQuotaConfirmationRequiredException;
use App\Exceptions\Booking\BookingRefusedException;
use App\Exceptions\Booking\DuplicateAttendeeException;
use App\Exceptions\Booking\OverCapacityConfirmationRequiredException;
use App\Exceptions\Booking\ScheduleDriftConfirmationRequiredException;
use App\Exceptions\Booking\SessionNotActiveException;
use App\Models\Clinic;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Availability\DailyBookingWindow;
use App\Services\Realtime\RealtimeNotifier;
use App\Services\Scheduling\PlacementResult;
use App\Services\Scheduling\PositionClaimService;
use App\Services\Scheduling\SessionPlacement;
use App\Services\Scheduling\SessionPlacementBuilder;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Scheduling Spec §4 — the authoritative path by which a booking comes into
 * existence, for both actors.
 *
 * One method, one transaction, one lock. The sequence is §4's, in order:
 * validate the session, determine the channel (§7.7), validate capacity (§18),
 * claim a position (§8.3), take a queue number where one is available (§5),
 * and persist.
 *
 * **The session row is locked as the first act inside the transaction**, and
 * every count, claim and capacity evaluation happens inside it. A count read
 * before the lock is worthless — another booking can land between the read and
 * the write. This is what makes two patients competing for the last position
 * resolve to exactly one winner (§17, concurrency rule). The unique index on
 * `(session, sort_key, is_active)` is a backstop against a logic regression, not
 * the mechanism: a constraint violation surfaces as a server error rather than
 * a clean refusal, so it must never be what is relied upon.
 */
class BookingService
{
    public function __construct(
        private readonly SessionPlacementBuilder $placements,
        private readonly PositionClaimService $claim,
        private readonly DailyBookingWindow $window,
        private readonly BookingChannelResolver $channels,
        private readonly CapacityGuard $capacity,
        private readonly PatientIdentityResolver $identity,
        private readonly AttendeeNameNormalizer $names,
        private readonly RealtimeNotifier $realtime,
        private readonly StaffPlacementChannelResolver $staffChannels,
        private readonly SessionSchedule $schedule,
    ) {}

    public function create(BookingRequest $request, ?CarbonImmutable $now = null): Visit
    {
        $now ??= CarbonImmutable::now();

        // Read-only, pre-transaction snapshot for the queue-shift diff after
        // commit (RealtimeNotifier::queueMayHaveShifted — see its docblock
        // for why this is safe to take outside the session lock).
        $before = $this->realtime->snapshotExpectedTimes($request->sessionVisitId);

        return DB::transaction(function () use ($request, $now, $before) {
            $session = SessionVisit::query()
                ->lockForUpdate()
                ->findOrFail($request->sessionVisitId);

            if ($session->status !== 'open') {
                throw SessionNotActiveException::forStatus($session->status, 'book');
            }

            $clinic = $session->clinic;
            $assessment = $this->capacity->assess($session);

            // Staff and patients differ in their gate, not in their
            // classification (§7.7), so they are decided by separate paths.
            $staffChannels = $request->isStaffBooking()
                ? $this->staffChannels->resolve($session, $clinic, $now)
                : null;

            $channel = $staffChannels !== null
                ? $staffChannels->channel
                : $this->determinePatientChannel($session, $clinic, $now, $assessment);

            $attendeeName = $request->attendeeName ?? $request->patient->full_name;
            $clinicPatient = $this->identity->clinicRecordFor($clinic, $request->patient);
            $normalized = $this->names->normalize($attendeeName);

            $this->assertAttendeeNotAlreadyBooked($session, (int) $clinicPatient->id, $normalized, $attendeeName);
            $this->assertCapacityPermits($request, $assessment);
            $overAdvanceQuota = $this->advanceQuotaExceededByStaff($request, $session, $staffChannels);
            $this->assertRequestedTimeNotInPast($request, $now);

            $sessionPlacement = $this->placements->forSession($session, $now);

            $this->assertRequestedTimeAfterEffectiveStart($request, $session, $sessionPlacement);

            $placement = $this->claimPlace($request, $sessionPlacement, $now, $staffChannels, $channel, $overAdvanceQuota);

            if (! $placement->isPlaced()) {
                throw BookingRefusedException::placement($placement->refusal);
            }

            $slotBaseline = $this->requestedSlotTimeFor($sessionPlacement, $request->requestedTime, $placement);

            $this->assertPlacementConfirmed($request, $sessionPlacement, $placement, $channel, $slotBaseline);

            $visit = Visit::query()->create([
                'clinic_id' => $session->clinic_id,
                'session_visit_id' => $session->id,
                'clinic_patient_id' => $clinicPatient->id,
                'queue_number' => $placement->queueNumber,
                'sort_key' => $placement->sortKey,
                'status' => 'booked',
                'booked_at' => $now,
                // Spec §12.2b — persisted only for an explicit staff-directed
                // request; never for an ordinary forward-search (route c)
                // booking, which never carries a requestedTime.
                //
                // ->utc(): Eloquent's datetime cast writes whatever wall-clock
                // digits the Carbon instance currently displays, without
                // converting to UTC first — every other persisted timestamp in
                // this codebase already carries no explicit offset (built from
                // bare `now()`/app-default tz), so this is the one column that
                // must be normalized explicitly, or its stored instant would
                // silently disagree with its own displayed clock digits by the
                // clinic's UTC offset the moment it round-trips through the DB.
                'requested_slot_time' => $slotBaseline?->utc(),
                'booked_by_staff_id' => $request->bookedByStaff?->id,
                'attendee_name' => $request->attendeeName,
                // Always populated, even for a self-booking: MySQL permits many
                // NULLs under a unique index, so a null here would defeat the
                // duplicate-attendee constraint entirely (§4.1).
                'attendee_name_normalized' => $normalized,
                'booking_channel' => $channel->value,
                // §18.3 — an immutable snapshot, written once, never revised.
                'is_over_capacity' => $this->capacity->isOverCapacity($assessment),
            ]);

            // PATIENT_SSE_DOCS.md §7.1, STAFF_SSE_DOCS.md §7.1 — only after
            // this transaction actually commits.
            DB::afterCommit(function () use ($visit, $request, $session, $before, $assessment) {
                $actor = $request->isStaffBooking()
                    ? ['type' => 'staff', 'id' => (int) $request->bookedByStaff->id]
                    : ['type' => 'patient', 'id' => (int) $request->patient->id];

                $fresh = $visit->fresh(['clinicPatient']);

                $this->realtime->visitChanged($fresh, 'booked', $actor);
                $this->realtime->queueMayHaveShifted($session, $before, excludeVisitId: $fresh->id);

                // §18 / NOTIFICATION_SYSTEM_PLAN.md §2.2 S4 — staff are told
                // once the session is full, and again for each booking beyond
                // it. Reported, never enforced: the booking above has already
                // been decided and committed, and this changes nothing about
                // it.
                if ($assessment->resultingActive >= $assessment->maxPatients) {
                    event(new CapacityThresholdReached($session, $assessment));
                }
            });

            return $visit;
        });
    }

    /**
     * Spec §12.2b — the literal clock-time input a rank's Expected Time is
     * derived from: the time staff typed for a directed claim, an insertion or a
     * vacated place, or —
     * for an ordinary forward-search (route c) placement, including one where a
     * `requestedTime` fell outside the session's positions and the forward
     * search took over — the time it was promised while the session was running
     * late (v9, `PositionClaimService::promisedTimeFor()`). Null for a route c
     * booking made with no delay running: its slot time stays derived.
     */
    private function requestedSlotTimeFor(
        SessionPlacement $sessionPlacement,
        ?CarbonImmutable $requestedTime,
        PlacementResult $placement,
    ): ?CarbonImmutable {
        // A time typed by staff is kept exactly: a directed claim, an insertion
        // (§8.5) or a vacated place taken at that time. Nothing is rounded to a
        // slot start and no Δ is added; if the appointment ahead runs past it,
        // the cascade publishes it later (§12.2a) and the employee confirmed
        // that beforehand (§8.4a).
        if ($this->claim->honoursTypedTime($placement, $requestedTime)) {
            return $requestedTime;
        }

        // Anything else keeps the time it was promised while the session was
        // running late (§12.2b, v9) — or none, when it was not.
        return $this->claim->promisedTimeFor($sessionPlacement, $placement);
    }

    /**
     * Spec §8.4 / §8.5 — nothing the employee did not see is ever applied.
     *
     * Collects everything that makes the placement differ from the request
     * (an extra appointment instead of the typed time, a booking placed after
     * the appointment that overlaps the typed time, an Advance booking past the
     * planned end) and,
     * unless the employee has already confirmed *this* outcome, stops with a
     * confirmation that says exactly what will happen. Only staff can reach
     * any of these: a patient never types a time and is refused instead.
     */
    private function assertPlacementConfirmed(
        BookingRequest $request,
        SessionPlacement $sessionPlacement,
        PlacementResult $placement,
        BookingChannel $channel,
        ?CarbonImmutable $slotBaseline,
    ): void {
        if (! $request->isStaffBooking()) {
            return;
        }

        $adjustments = $placement->adjustments;

        $overlap = $this->claim->overlapAdjustment($sessionPlacement, $placement, $request->requestedTime);

        if ($overlap !== null) {
            $adjustments[] = $overlap;
        }

        $outsideWindow = $this->claim->windowAdjustment($sessionPlacement, $placement, $channel, $request->requestedTime);

        if ($outsideWindow !== null) {
            $adjustments[] = $outsideWindow;
        }

        if ($adjustments === []) {
            return;
        }

        $shownTime = $this->claim->shownTimeFor($sessionPlacement, $placement, $slotBaseline);

        if ($this->isConfirmedFor($request, $shownTime)) {
            return;
        }

        throw ScheduleDriftConfirmationRequiredException::forPlacement(
            $adjustments,
            $shownTime,
            $placement,
            $request->requestedTime,
        );
    }

    /**
     * A confirmation is honoured only for the outcome the employee was shown.
     * When the client echoes that outcome's time, it must still be the outcome
     * recomputed under the session lock; if it moved in the meantime the
     * employee is asked again rather than confirming something they never saw.
     */
    private function isConfirmedFor(BookingRequest $request, CarbonImmutable $shownTime): bool
    {
        if (! $request->confirmScheduleDrift) {
            return false;
        }

        return $request->confirmedPlacementTime === null
            || $request->confirmedPlacementTime->equalTo($shownTime);
    }

    /**
     * Spec §7.7, §18.1 — a staff booking classified Advance when the Advance
     * quota is already used up is warned about and proceeds only on explicit
     * confirmation. Patients never reach this: they are refused by the channel
     * decision. Returns whether the booking is past the quota.
     */
    private function advanceQuotaExceededByStaff(
        BookingRequest $request,
        SessionVisit $session,
        ?StaffPlacementChannels $staffChannels,
    ): bool {
        if ($staffChannels === null || ! $staffChannels->pastAdvanceQuota()) {
            return false;
        }

        if (! $request->confirmAdvanceQuota) {
            throw AdvanceQuotaConfirmationRequiredException::forQuota(
                (int) $staffChannels->advanceQuota,
                $staffChannels->advanceHeld,
                (int) $session->max_patients,
            );
        }

        return true;
    }

    /**
     * Where the booking sits: a place the employee chose from the offered list
     * (Spec v12, route (c′)), a typed time or none (§8.3, §8.4).
     *
     * A chosen place is looked up among the places the session offers *now*,
     * under the lock, for the same channel the list was cut for — so what was
     * listed can be booked, and what is no longer there is refused.
     */
    private function claimPlace(
        BookingRequest $request,
        SessionPlacement $sessionPlacement,
        CarbonImmutable $now,
        ?StaffPlacementChannels $staffChannels,
        BookingChannel $channel,
        bool $overAdvanceQuota,
    ): PlacementResult {
        // §8.3.2: a staff booking with no time may take the place a cancelled
        // insertion left, and stays unnumbered like any insertion. A patient is
        // never left without a number.
        $mayReuseVacatedInsertion = $request->isStaffBooking() && ! $request->mustReceiveQueueNumber;

        if ($request->chosenSlotKey !== null && $staffChannels !== null) {
            return $this->claim->claimChosenPlace(
                $sessionPlacement,
                $now,
                $request->chosenSlotKey,
                $staffChannels->offeredChannel(),
                mayExtendBeyondMap: true,
                mayReuseVacatedInsertion: $mayReuseVacatedInsertion,
            );
        }

        return $this->claim->claim(
            $sessionPlacement,
            $now,
            $request->requestedTime,
            // §9: "A clinic employee may add a patient manually at any
            // time, including after the Daily window has closed and after
            // the session has passed its planned end." Two situations leave
            // the map with nothing to give — every position claimed (an
            // over-capacity addition, §18.4) and every position already
            // elapsed (a late-in-the-day walk-in) — and staff must be able
            // to add in both. A patient has no such guarantee and is
            // refused, which is why this turns on the actor.
            mayExtendBeyondMap: $request->isStaffBooking(),
            // §8.4 route (c): the forward search may only take a position
            // this channel is allowed to hold, which is what spreads
            // Advance across the session instead of clustering it (§6.3.2).
            // A staff booking past the Advance quota stays Advance but
            // takes any free position, like a Daily booking would: the
            // quota's own positions are by definition used up.
            channel: $overAdvanceQuota ? BookingChannel::Daily : $channel,
            // §7.7: a patient's Advance booking must start inside the
            // planned duty. Staff are asked to confirm instead, below.
            enforceAdvanceWindow: ! $request->isStaffBooking(),
            mayReuseVacatedInsertion: $mayReuseVacatedInsertion,
        );
    }

    /**
     * §7.7 — the patient's channel follows the selected session and the
     * creation time. Patients are held to the Daily gate that staff are not
     * (invariant 16); the staff half of classification is
     * `StaffPlacementChannelResolver`, shared with the available-slots list.
     */
    private function determinePatientChannel(
        SessionVisit $session,
        ?Clinic $clinic,
        CarbonImmutable $now,
        CapacityAssessment $assessment,
    ): BookingChannel {
        $day = $this->schedule->dayOf((string) $session->session_date, $clinic?->timezone, $now);

        if ($day === SessionDay::Past) {
            throw BookingRefusedException::channel(ChannelRefusal::SessionDateInPast);
        }

        $capacityRemaining = $assessment->currentActive < $assessment->maxPatients;

        $windowState = $this->window->state(
            $clinic,
            $session,
            Carbon::parse($now->toIso8601String()),
            $capacityRemaining,
        );

        $decision = $this->channels->forPatient(
            $day === SessionDay::Future,
            $windowState,
            $this->advanceCapacityRemains($session, $assessment),
            $capacityRemaining,
        );

        if (! $decision->isAllowed()) {
            throw BookingRefusedException::channel($decision->refusal);
        }

        return $decision->channel;
    }

    /**
     * Advance is bounded by the quota *and* by total capacity — an Advance
     * booking is still an appointment (§18.1), and the smaller ceiling governs.
     */
    private function advanceCapacityRemains(SessionVisit $session, CapacityAssessment $assessment): bool
    {
        if ($assessment->currentActive >= $assessment->maxPatients) {
            return false;
        }

        $quota = $session->advance_booking_quota;

        if ($quota === null) {
            return true;
        }

        return $this->capacity->advanceHeld($session) < (int) $quota;
    }

    /**
     * §18.4 — patients are refused, staff are warned and proceed on confirmation.
     */
    private function assertCapacityPermits(BookingRequest $request, CapacityAssessment $assessment): void
    {
        if (! $assessment->wouldExceed()) {
            return;
        }

        if (! $request->isStaffBooking()) {
            // No Visit is created, not even provisionally: no position claimed,
            // no queue number issued, no capacity state touched. Patients have
            // no override and no flag unlocks one (invariant 9).
            throw BookingRefusedException::channel(ChannelRefusal::NoDailyCapacityRemaining);
        }

        if (! $request->confirmOverCapacity) {
            throw OverCapacityConfirmationRequiredException::forAssessment($assessment);
        }
    }

    /**
     * Scheduling Spec §8.4 corollary, extended to routes (a)/(b)'s claimed-slot
     * branch. An explicit `requested_time` (staff only — patients never send
     * one) that has already elapsed is refused outright: silently redirecting
     * it to the nearest open slot would confirm a different appointment than
     * the one the employee asked for. Automatic placement (no requested time)
     * is unaffected — the forward search already skips elapsed positions.
     */
    private function assertRequestedTimeNotInPast(BookingRequest $request, CarbonImmutable $now): void
    {
        if ($request->requestedTime === null || ! $request->requestedTime->lessThan($now)) {
            return;
        }

        throw BookingRefusedException::placement(PlacementRefusal::RequestedTimeInPast);
    }

    /**
     * Spec §8.4, §8.5 — a requested time must fall after the duty effectively
     * starts. While the duty has not started that is the planned start (a
     * plan is all there is); once it has started, strictly after
     * `actual_started_at`. Refused outright, never redirected to forward
     * search: the employee named a specific clock time.
     */
    private function assertRequestedTimeAfterEffectiveStart(
        BookingRequest $request,
        SessionVisit $session,
        SessionPlacement $sessionPlacement,
    ): void {
        $requested = $request->requestedTime;

        if ($requested === null) {
            return;
        }

        $startedAt = $session->actual_started_at;

        $tooEarly = $startedAt !== null
            ? $requested->lessThanOrEqualTo(CarbonImmutable::parse($startedAt))
            : $requested->lessThan($sessionPlacement->plannedStart);

        if ($tooEarly) {
            throw BookingRefusedException::placement(PlacementRefusal::RequestedTimeBeforeSessionStart);
        }
    }

    /**
     * §4.1 — an account may hold several bookings in one session for different
     * attendees, but never two for the same one.
     */
    private function assertAttendeeNotAlreadyBooked(
        SessionVisit $session,
        int $clinicPatientId,
        string $normalized,
        string $attendeeName,
    ): void {
        $exists = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('clinic_patient_id', $clinicPatientId)
            ->where('attendee_name_normalized', $normalized)
            ->where('status', '!=', 'cancelled')
            ->exists();

        if ($exists) {
            throw DuplicateAttendeeException::forAttendee($attendeeName);
        }
    }
}

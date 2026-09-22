<?php

namespace App\Services\Booking;

use App\Enums\BookingChannel;
use App\Enums\ChannelRefusal;
use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use App\Events\CapacityThresholdReached;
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

            $channel = $this->determineChannel($request, $session, $clinic, $now, $assessment);

            $attendeeName = $request->attendeeName ?? $request->patient->full_name;
            $clinicPatient = $this->identity->clinicRecordFor($clinic, $request->patient);
            $normalized = $this->names->normalize($attendeeName);

            $this->assertAttendeeNotAlreadyBooked($session, (int) $clinicPatient->id, $normalized, $attendeeName);
            $this->assertCapacityPermits($request, $assessment);
            $this->assertRequestedTimeNotInPast($request, $now);

            $sessionPlacement = $this->placements->forSession($session);

            $placement = $this->claim->claim(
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
                channel: $channel,
                confirmProposedAlternative: $request->confirmScheduleDrift,
            );

            if ($placement->needsConfirmation()) {
                throw ScheduleDriftConfirmationRequiredException::forAlternative(
                    $placement->proposedAlternative,
                    $sessionPlacement->nominalTimeFor($placement->proposedAlternative->position),
                );
            }

            if (! $placement->isPlaced()) {
                throw BookingRefusedException::placement($placement->refusal);
            }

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
                'requested_slot_time' => $this->requestedSlotTimeFor($session, $sessionPlacement, $request->requestedTime, $placement)?->utc(),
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
     * Spec §12.2b — the literal clock-time input a directed/gap-inserted rank's
     * Expected Time is derived from. Null for every ordinary forward-search
     * (route c) placement, including the case where a `requestedTime` was
     * given but fell outside the session's positions and the forward search
     * took over instead — that placement is route c in substance, and giving
     * it a `requested_slot_time` would wrongly exclude it from the flat-Δ term
     * every other route c appointment carries.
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
            // A directed slot claim snaps to the claimed position's own
            // undelayed grid time — unchanged placement arithmetic
            // (SessionPlacement::nominalTimeFor()), now also the rank's
            // nominal_slot_time, with no Δ term added.
            PlacementRoute::DirectedSlotClaim => $sessionPlacement->nominalTimeFor((int) $placement->position),
            // A gap insertion has no position and so no grid to snap to
            // (§12.1a); its baseline is the literal requested time as typed,
            // shifted later only when Decision B's same-gap spacing rule
            // (§12.7 rules 1/3, scoped to this gap) requires it.
            PlacementRoute::GapInsertion => $this->claim->resolveGapInsertionTime(
                $requestedTime,
                $this->existingGapSiblingTimes($session, (int) $placement->sortKey),
                $session->consultationDurationMinutes(),
            ),
            default => null,
        };
    }

    /**
     * The `requested_slot_time` of every live visit already inserted into the
     * same gap as `$sortKey` — Decision B's comparison set, scoped to the gap
     * only (§8.5's originally-adjacent pair this key falls between).
     *
     * @return list<CarbonImmutable>
     */
    private function existingGapSiblingTimes(SessionVisit $session, int $sortKey): array
    {
        $low = intdiv($sortKey, SessionPlacement::KEY_STEP) * SessionPlacement::KEY_STEP;
        $high = $low + SessionPlacement::KEY_STEP;

        // ->get()->pluck() (Collection::pluck), never Builder::pluck(): the
        // latter can bypass the model's `requested_slot_time` datetime cast
        // and return a naive value, silently losing the clinic's timezone
        // offset and comparing against the wrong instant.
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
     * §7.7 — the channel follows the selected session and the creation time,
     * never the creator. Staff are held to the same classification but not to
     * the patient's gate: they may add at any time (§7.4, §9).
     */
    private function determineChannel(
        BookingRequest $request,
        SessionVisit $session,
        ?Clinic $clinic,
        CarbonImmutable $now,
        CapacityAssessment $assessment,
    ): BookingChannel {
        $timezone = $clinic?->timezone ?: config('app.timezone');
        $sessionDate = CarbonImmutable::parse(substr((string) $session->session_date, 0, 10), $timezone);
        $today = $now->setTimezone($timezone)->startOfDay();

        if ($sessionDate->lessThan($today)) {
            throw BookingRefusedException::channel(ChannelRefusal::SessionDateInPast);
        }

        $capacityRemaining = $assessment->currentActive < $assessment->maxPatients;

        $windowState = $this->window->state(
            $clinic,
            $session,
            Carbon::parse($now->toIso8601String()),
            $capacityRemaining,
        );

        $isFuture = $sessionDate->greaterThan($today);

        $decision = $request->isStaffBooking()
            ? $this->channels->forStaff(
                $isFuture,
                $this->window->hasOpened($clinic, (string) $session->session_date, (string) $session->start_time, Carbon::parse($now->toIso8601String())),
            )
            : $this->channels->forPatient(
                $isFuture,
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

        $advanceHeld = Visit::query()
            ->where('session_visit_id', $session->id)
            ->where('booking_channel', BookingChannel::Advance->value)
            ->where('status', '!=', 'cancelled')
            ->count();

        return $advanceHeld < (int) $quota;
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

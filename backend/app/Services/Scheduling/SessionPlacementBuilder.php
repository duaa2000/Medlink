<?php

namespace App\Services\Scheduling;

use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;

/**
 * Reads one session's placement state out of the database and hands
 * PositionClaimService the immutable snapshot it works on.
 *
 * Extracted so booking creation and postponement build that snapshot the same
 * way. They must: a booking and a re-placement compete for the same positions,
 * and two constructions that disagreed about which keys are taken would hand
 * the same slot to two appointments.
 *
 * **A vacated visit keeps its key in `claimedKeys`.** That is the whole point
 * rather than an oversight — §11 and §13: a vacated place is not handed back to
 * the queue, so the queue behind it does not shuffle up. Same-day postponement
 * depends on it directly, since the appointment it leaves behind is precisely a
 * cancelled row holding a key.
 *
 * **`liveClaimedKeys` excludes it, on purpose** (§8.3.2). It feeds only route
 * (c)'s forward search, so a `cancelled`, `no_show`, or same-day-postponed-away
 * visit's place becomes available there — and there only. Every other consumer
 * of `claimedKeys` (route (b), the gap-insertion cap, §8.3.1's append sizing)
 * is unaffected.
 */
final class SessionPlacementBuilder
{
    public function __construct(
        private readonly PlacementMapBuilder $map,
        private readonly SessionSchedule $schedule,
        private readonly SessionDelayService $delay = new SessionDelayService,
        private readonly ExpectedTimeCalculator $calculator = new ExpectedTimeCalculator,
    ) {}

    public function forSession(SessionVisit $session, ?CarbonImmutable $now = null): SessionPlacement
    {
        $timezone = $session->clinic?->timezone;
        $now ??= CarbonImmutable::now($timezone ?: config('app.timezone'));

        $plannedStart = $this->schedule->plannedStartAt(
            (string) $session->session_date,
            (string) $session->start_time,
            $timezone,
        );

        $keyed = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotNull('sort_key')
            ->get(['sort_key', 'status', 'place_released_at']);

        $claimedKeys = $keyed
            ->map(static fn (Visit $visit): int => (int) $visit->sort_key)
            ->all();

        // A place is held by a row that still occupies it: not cancelled, not
        // a no-show, not postponed away, and not a patient who was examined out
        // of turn and released it (Spec v11 §10).
        $liveClaimedKeys = $keyed
            ->filter(static fn (Visit $visit): bool => $visit->holdsItsPlace())
            ->map(static fn (Visit $visit): int => (int) $visit->sort_key)
            ->all();

        // Every `queue_number` the session holds now. A vacated visit has
        // released its number (§8.3.2), so these are exactly the numbers no new
        // occupant may be given — and, for a session that pre-dates v8, they
        // include the above-the-map numbers its vacated-slot reuses were given.
        $takenQueueNumbers = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotNull('queue_number')
            ->get(['queue_number'])
            ->map(static fn (Visit $visit): int => (int) $visit->queue_number)
            ->all();

        // Read through a resolver of its own: the container's is memoised per
        // request, and this snapshot is taken under the session lock, after
        // other writes of the same request.
        $resolver = new ExpectedTimeResolver($this->calculator, $this->schedule, $this->delay);

        return new SessionPlacement(
            plannedStart: $plannedStart,
            durationMinutes: $session->consultationDurationMinutes(),
            map: $this->map->forSession($session),
            claimedKeys: $claimedKeys,
            liveClaimedKeys: $liveClaimedKeys,
            highestIssuedQueueNumber: $takenQueueNumbers === [] ? 0 : max($takenQueueNumbers),
            delaySeconds: $this->delay->flatDelaySeconds($session, $plannedStart, $now),
            plannedEnd: $this->schedule->plannedEndAt(
                (string) $session->session_date,
                (string) $session->end_time,
                $timezone,
            ),
            rankStartsByKey: $resolver->startTimesByKey($session),
            takenQueueNumbers: $takenQueueNumbers,
            rankFinishesByKey: $resolver->finishTimesByKey($session),
        );
    }
}

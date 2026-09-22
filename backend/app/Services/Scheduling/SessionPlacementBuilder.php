<?php

namespace App\Services\Scheduling;

use App\Enums\VisitStatus;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Sessions\SessionSchedule;

/**
 * Reads one session's placement state out of the database and hands
 * PositionClaimService the immutable snapshot it works on.
 *
 * Extracted so booking creation and postponement build that snapshot the same
 * way. They must: a booking and a re-placement compete for the same positions,
 * and two constructions that disagreed about which keys are taken would hand
 * the same slot to two appointments.
 *
 * **Cancelled appointments keep their keys in `claimedKeys`.** That is the
 * whole point rather than an oversight — §11 and §13: a cancelled appointment's
 * position is not handed to someone else, so the queue behind it does not
 * shuffle up. Same-day postponement depends on it directly, since the
 * appointment it leaves behind is precisely a cancelled row holding a key.
 *
 * **`liveClaimedKeys` excludes them, on purpose** (v7 §8.3, proposed). It feeds
 * only route (c)'s forward search, so a `cancelled`, `no_show`, or
 * same-day-postponed-away visit's position becomes available there —
 * and there only. Every other consumer of `claimedKeys` (route (b), the
 * gap-insertion cap, §8.3.1's append sizing) is unaffected.
 */
final class SessionPlacementBuilder
{
    public function __construct(
        private readonly PlacementMapBuilder $map,
        private readonly SessionSchedule $schedule,
    ) {}

    public function forSession(SessionVisit $session): SessionPlacement
    {
        $keyed = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotNull('sort_key')
            ->get(['sort_key', 'status']);

        $claimedKeys = $keyed
            ->map(static fn (Visit $visit): int => (int) $visit->sort_key)
            ->all();

        $vacated = [VisitStatus::Cancelled->value, VisitStatus::NoShow->value];

        $liveClaimedKeys = $keyed
            ->reject(static fn (Visit $visit): bool => in_array($visit->status, $vacated, true))
            ->map(static fn (Visit $visit): int => (int) $visit->sort_key)
            ->all();

        // Every `queue_number` this session has ever handed out, live or
        // vacated — not just the canonical positions in `claimedKeys`. A
        // vacated-slot reuse or a past-the-map append hands out a number for
        // a position that mints no new canonical key, so PositionClaimService
        // ::nextFreshQueueNumber() cannot rely on claimedKeys alone to avoid
        // reissuing it to a second such booking in the same session.
        $highestIssuedQueueNumber = (int) Visit::query()
            ->where('session_visit_id', $session->id)
            ->max('queue_number');

        return new SessionPlacement(
            plannedStart: $this->schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            ),
            durationMinutes: $session->consultationDurationMinutes(),
            map: $this->map->forSession($session),
            claimedKeys: $claimedKeys,
            liveClaimedKeys: $liveClaimedKeys,
            highestIssuedQueueNumber: $highestIssuedQueueNumber,
        );
    }
}

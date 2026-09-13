<?php

namespace App\Services\Scheduling;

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
 */
final class SessionPlacementBuilder
{
    public function __construct(
        private readonly PlacementMapBuilder $map,
        private readonly SessionSchedule $schedule,
    ) {}

    public function forSession(SessionVisit $session): SessionPlacement
    {
        $claimedKeys = Visit::query()
            ->where('session_visit_id', $session->id)
            ->whereNotNull('sort_key')
            ->pluck('sort_key')
            ->map(static fn ($key): int => (int) $key)
            ->all();

        return new SessionPlacement(
            plannedStart: $this->schedule->plannedStartAt(
                (string) $session->session_date,
                (string) $session->start_time,
                $session->clinic?->timezone,
            ),
            durationMinutes: $session->consultationDurationMinutes(),
            map: $this->map->forSession($session),
            claimedKeys: $claimedKeys,
        );
    }
}

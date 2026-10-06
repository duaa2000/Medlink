<?php

namespace App\Services\Scheduling;

use App\Exceptions\Booking\SessionNotActiveException;
use App\Models\SessionVisit;
use App\Services\Booking\StaffPlacementChannelResolver;
use App\Services\Sessions\SessionDelayService;
use App\Services\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec v12 §8.4 — the times a staff booking could take, for the
 * employee to choose from.
 *
 * **It enumerates the same places the automatic search walks.** The list is
 * cut from `PositionClaimService::offeredPlaces()` — the one predicate for "may
 * a booking take this place" — so a listed time can always be booked (until
 * someone else takes it) and the list cannot drift from the booking that
 * follows. Nothing here decides availability.
 *
 * Three groups are listed, merged and de-duplicated:
 *
 *  - the **first empty slot** — the first position nobody has ever booked;
 *  - every **vacated place** still ahead — cancelled, no-show, postponed away,
 *    or released by an out-of-turn examination (§8.3.2);
 *  - the **end of the queue** — the first place after the last one claimed, or
 *    the extra appointment staff may always add (§8.3.1).
 *
 * The list says nothing about why a time is on it: each entry is a key and a
 * time. Read-only and derived — nothing is stored or reserved (§20.2).
 */
class AvailableSlotsService
{
    public function __construct(
        private readonly SessionPlacementBuilder $placements,
        private readonly PositionClaimService $claim,
        private readonly StaffPlacementChannelResolver $channels,
        private readonly ExpectedTimeCalculator $calculator,
        private readonly SessionSchedule $schedule,
        private readonly SessionDelayService $delay,
    ) {}

    public function forSession(SessionVisit $session, ?CarbonImmutable $now = null): AvailableSlots
    {
        $clinic = $session->clinic;
        $timezone = $clinic?->timezone ?: config('app.timezone');
        $now ??= CarbonImmutable::now($timezone);

        // Same order as BookingService: a session that takes no bookings has
        // nothing to offer, whatever its date.
        if ($session->status !== 'open') {
            throw SessionNotActiveException::forStatus($session->status, 'book');
        }

        $channels = $this->channels->resolve($session, $clinic, $now);
        $placement = $this->placements->forSession($session, $now);

        $offered = $this->claim->offeredPlaces(
            $placement,
            $now,
            $channels->offeredChannel(),
            mayExtendBeyondMap: true,
            mayReuseVacatedInsertion: true,
        );

        $listed = $this->listed($placement, $offered);

        $starts = $this->startsIfBooked($session, $placement, $listed);

        $slots = [];

        foreach ($listed as $key => $place) {
            $slots[] = new AvailableSlot($key, $starts[$key]->setTimezone($timezone));
        }

        return new AvailableSlots((int) $session->id, $now->setTimezone($timezone), $slots);
    }

    /**
     * The places to show, by internal key (queue order).
     *
     * @param  list<PlacementResult>  $offered  Everything a booking may take, in queue order.
     * @return array<int, PlacementResult>
     */
    private function listed(SessionPlacement $placement, array $offered): array
    {
        $tail = $placement->highestClaimedKey();
        $firstEmptySeen = false;
        $endOfQueueSeen = false;
        $listed = [];

        foreach ($offered as $place) {
            $key = (int) $place->sortKey;

            // A claimed key that is offered at all is one whose occupant left it.
            $isVacated = $placement->isKeyClaimed($key);

            $isFirstEmpty = ! $isVacated && ! $firstEmptySeen && $this->isMapPosition($placement, $place);
            $isEndOfQueue = ! $endOfQueueSeen && $key > $tail;

            $firstEmptySeen = $firstEmptySeen || $isFirstEmpty;
            $endOfQueueSeen = $endOfQueueSeen || $isEndOfQueue;

            if ($isVacated || $isFirstEmpty || $isEndOfQueue) {
                $listed[$key] = $place;
            }
        }

        ksort($listed);

        return $listed;
    }

    /**
     * A position of the day's placement map, as opposed to an extra one past it.
     */
    private function isMapPosition(SessionPlacement $placement, PlacementResult $place): bool
    {
        return $place->position !== null && $place->position <= $placement->positionCount();
    }

    /**
     * The Expected Time each listed place would publish, from the same cascade
     * the queue itself is published by — not `nominal + Δ`, which ignores a
     * predecessor pushing the place later.
     *
     * @param  array<int, PlacementResult>  $listed
     * @return array<int, CarbonImmutable>
     */
    private function startsIfBooked(SessionVisit $session, SessionPlacement $placement, array $listed): array
    {
        $promised = [];

        foreach ($listed as $key => $place) {
            $promised[$key] = $this->claim->promisedTimeFor($placement, $place);
        }

        // A new resolver, never the container's request-scoped one: it memoises a
        // session's ordering, and this reads the session as it is right now.
        return (new ExpectedTimeResolver($this->calculator, $this->schedule, $this->delay))
            ->startsIfBooked($session, $promised);
    }
}

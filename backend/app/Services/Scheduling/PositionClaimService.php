<?php

namespace App\Services\Scheduling;

use App\Enums\BookingChannel;
use App\Enums\DistributionLabel;
use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8.3–§8.5 — decides where a booking sits and what key and
 * number it takes.
 *
 * This is the **only** place that decides a `sort_key` or a `queue_number`.
 * Keeping that single-writer property is what makes "no patient is ever
 * renumbered" auditable rather than merely intended: there is one function to
 * read, and it never returns a key or number belonging to an existing booking.
 *
 * Pure. It takes a snapshot of the session's placement state and the current
 * moment, and returns a decision. Persisting that decision — under the session
 * row lock, inside the booking transaction — belongs to the caller, so the
 * rules here can be tested exhaustively without a database.
 *
 * **Availability is not permission** (§8.3). A free position says only that it
 * is free. Whether this booking may exist at all is settled earlier, by channel
 * (§7.7) and capacity (§18). This service is reached only once that is decided.
 */
class PositionClaimService
{
    /** Spec §8.5 — at most 3 insertions between the same two adjacent positions. */
    public const MAX_INSERTIONS_PER_GAP = 3;

    /**
     * @param  CarbonImmutable|null  $requestedTime  A staff-chosen time, or null
     *                                               for "wherever fits next", which
     *                                               is also every patient booking.
     * @param  BookingChannel  $channel  Which labels this booking may take on the
     *                                   forward search (§8.4 route (c)). Defaults to
     *                                   Daily because Daily may take any unclaimed
     *                                   position — the permissive case, not a fudge.
     */
    public function claim(
        SessionPlacement $placement,
        CarbonImmutable $now,
        ?CarbonImmutable $requestedTime = null,
        bool $mayExtendBeyondMap = false,
        BookingChannel $channel = BookingChannel::Daily,
    ): PlacementResult {
        if ($requestedTime !== null) {
            $directed = $this->claimAtRequestedTime($placement, $now, $requestedTime);

            if ($directed !== null) {
                return $directed;
            }
        }

        $forward = $this->claimFirstForwardPosition($placement, $now, $channel);

        if ($forward->isPlaced() || ! $mayExtendBeyondMap) {
            return $forward;
        }

        return $this->appendBeyondMap($placement);
    }

    /**
     * Spec §8.3.1 — a position past the end of the placement map, for a booking
     * the map has no room for.
     *
     * The map holds exactly `C` positions at fixed nominal times, so two
     * ordinary situations exhaust it while §9 still requires the booking to be
     * accepted:
     *
     *   - every position is claimed — the over-capacity addition of §18.4;
     *   - every remaining position has already elapsed — a walk-in arriving
     *     late in the day, which §8.4's forward-only search rightly skips so
     *     that no patient is handed a time in the past.
     *
     * The booking is appended after the last position and takes a real key and
     * a real number — not §8.5's unnumbered case, because it sits *after* every
     * numbered position rather than between two of them. No existing
     * appointment is moved, renumbered or re-keyed, so §13 is untouched.
     *
     * Reachable only when the caller permits it, which is only for staff. A
     * patient booking that exhausts the map is refused (§18.4); no client flag
     * reaches this path.
     */
    private function appendBeyondMap(SessionPlacement $placement): PlacementResult
    {
        $highestClaimedPosition = 0;

        foreach ($placement->claimedKeys as $key) {
            $highestClaimedPosition = max($highestClaimedPosition, intdiv($key, SessionPlacement::KEY_STEP));
        }

        $position = max($placement->positionCount(), $highestClaimedPosition) + 1;

        return PlacementResult::slotClaim(
            PlacementRoute::ForwardSlotClaim,
            $position,
            $placement->keyFor($position),
        );
    }

    /**
     * Routes (a) and (b) of §8.3, evaluated in the order the specification
     * gives. Returns null when the requested time yields neither — which means
     * the caller should fall back to the forward search of route (c).
     *
     * **No label check here, and that is deliberate.** §8.4 attaches the "label
     * the booking's channel may take" condition to route (c) only; route (b) is
     * defined as "the specific unclaimed slot the chosen time maps to", with no
     * such condition. The difference is the point: the map exists to spread
     * *automatic* placement, not to overrule an employee who named a time —
     * §9 guarantees staff may place a patient at any time. Adding the filter
     * here would refuse an ordinary staff booking for a reason no employee
     * could see.
     */
    private function claimAtRequestedTime(
        SessionPlacement $placement,
        CarbonImmutable $now,
        CarbonImmutable $requestedTime,
    ): ?PlacementResult {
        $position = $placement->positionAt($requestedTime);

        if ($position === null) {
            // The time falls outside the session's positions altogether. Rather
            // than refuse, fall through to the forward search: §9 lets staff add
            // a patient at any time, and the session may run past its planned
            // end (§15), so an out-of-range time is a hint, not an error.
            return null;
        }

        if ($placement->isPositionClaimed($position)) {
            return $this->insertIntoGapAfter($placement, $position);
        }

        // Spec §8.4 step 1, route (b) corollary: an unclaimed position whose
        // nominal time has already passed is not taken. Doing so would publish
        // an Expected Time in the past. Fall back to the forward search.
        if ($placement->nominalTimeFor($position)->lessThan($now)) {
            return null;
        }

        return PlacementResult::slotClaim(
            PlacementRoute::DirectedSlotClaim,
            $position,
            $placement->keyFor($position),
        );
    }

    /**
     * Route (c) of §8.3: the first unclaimed position at or after now
     * **carrying a label this booking's channel may take**, searching forward
     * only. Every patient booking takes this path.
     *
     * The label condition is §8.4 step 1 verbatim, and it is the whole reason
     * the placement map exists: without it an Advance booking takes position 1,
     * then 2, then 3, and Advance clusters at the front of the session —
     * exactly what §6.3.2 and invariant 11 exist to prevent.
     */
    private function claimFirstForwardPosition(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
    ): PlacementResult {
        for ($position = 1; $position <= $placement->positionCount(); $position++) {
            if ($placement->isPositionClaimed($position)) {
                continue;
            }

            if (! $this->channelMayTake($channel, $placement->labelFor($position))) {
                continue;
            }

            if ($placement->nominalTimeFor($position)->lessThan($now)) {
                continue;
            }

            return PlacementResult::slotClaim(
                PlacementRoute::ForwardSlotClaim,
                $position,
                $placement->keyFor($position),
            );
        }

        return PlacementResult::refused(PlacementRefusal::NoForwardPositionAvailable);
    }

    /**
     * Which labelled positions a channel may claim on the forward search.
     *
     * **Daily may take anything.** §8.3's "Available slot" is explicit: unused
     * Advance allocation flows to Daily, so a Daily claim takes an unfilled
     * Advance-labelled slot exactly as it would a Daily-labelled one. That is
     * what reproduces `Daily Capacity = C − A` with no release step (§6.1).
     *
     * **Advance may take only Advance-labelled positions**, which is what
     * spreads Advance across the session. This withholds nothing: Advance is
     * already bounded by the quota `Q`, and the map labels exactly `Q`
     * positions Advance (§6.3.2), so every opportunity Advance ever had is
     * still there — only its location changes.
     */
    private function channelMayTake(BookingChannel $channel, ?DistributionLabel $label): bool
    {
        if ($channel === BookingChannel::Daily) {
            return true;
        }

        return $label === DistributionLabel::Advance;
    }

    /**
     * Route (a) of §8.3, governed by §8.5.
     *
     * The new key goes strictly between the last entry already in this gap and
     * the gap's upper bound, so insertions into one gap keep their arrival
     * order. With a 1000-wide gap and the 3-per-gap cap the successive keys are
     * 1500, 1750, 1875 — never colliding and never exhausting the space, which
     * is why §8.2 needs no rebalancing mechanism.
     *
     * Note the specification does not say how several insertions into the same
     * gap order among themselves; arrival order is the deterministic reading
     * chosen here, and it is the one a clinic would expect of successive
     * walk-ins squeezed into the same slot.
     */
    private function insertIntoGapAfter(SessionPlacement $placement, int $position): PlacementResult
    {
        $existing = $placement->insertionKeysAfter($position);

        if (count($existing) >= self::MAX_INSERTIONS_PER_GAP) {
            // Spec §8.5: rejected outright. Never silently placed elsewhere and
            // never force-allowed with a warning — that is the over-capacity
            // rule (§18.4), a different situation with a different answer.
            return PlacementResult::refused(PlacementRefusal::GapFull);
        }

        $lowerBound = $existing === [] ? $placement->keyFor($position) : max($existing);
        $upperBound = $placement->keyFor($position) + SessionPlacement::KEY_STEP;

        $newKey = $lowerBound + intdiv($upperBound - $lowerBound, 2);

        if ($newKey <= $lowerBound || $newKey >= $upperBound) {
            // Unreachable while KEY_STEP is 1000 and the cap is 3, but a future
            // change to either could make it reachable, and silently emitting a
            // colliding key would corrupt the ordering the whole design rests on.
            return PlacementResult::refused(PlacementRefusal::GapFull);
        }

        return PlacementResult::gapInsertion($newKey);
    }
}

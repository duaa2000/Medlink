<?php

namespace App\Services\Scheduling;

use App\Enums\BookingChannel;
use App\Enums\DistributionLabel;
use App\Enums\PlacementAdjustment;
use App\Enums\PlacementRefusal;
use App\Enums\PlacementRoute;
use Carbon\CarbonImmutable;
use Generator;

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
     * @param  bool  $enforceAdvanceWindow  Patients only (Spec §7.7): an Advance
     *                                      booking may not take a position that
     *                                      starts at or after the planned end.
     *                                      Staff are not refused; they are asked
     *                                      to confirm instead (windowAdjustment()).
     * @param  bool  $mayReuseVacatedInsertion  Staff booking that may be left
     *                                          without a number (Spec §8.3.2): the
     *                                          forward search may take the place a
     *                                          cancelled insertion left. Never for a
     *                                          patient, and never for a postponed
     *                                          patient, who always receives a new
     *                                          number (§11a.1).
     *
     * Returns the placement that *would* be made. Anything that differs from
     * what the employee typed is recorded on the result as an adjustment — it is
     * never applied silently, and the caller owns the confirmation.
     */
    public function claim(
        SessionPlacement $placement,
        CarbonImmutable $now,
        ?CarbonImmutable $requestedTime = null,
        bool $mayExtendBeyondMap = false,
        BookingChannel $channel = BookingChannel::Daily,
        bool $enforceAdvanceWindow = false,
        bool $mayReuseVacatedInsertion = false,
    ): PlacementResult {
        if ($requestedTime !== null) {
            $directed = $this->claimAtRequestedTime($placement, $requestedTime, $mayReuseVacatedInsertion);

            if ($directed !== null) {
                return $directed;
            }
        }

        $forward = $this->claimFirstForwardPosition(
            $placement,
            $now,
            $channel,
            $enforceAdvanceWindow,
            $mayReuseVacatedInsertion,
        );

        $result = $forward->isPlaced() || ! $mayExtendBeyondMap
            ? $forward
            : $this->appendBeyondMap($placement);

        // The typed time yielded no position at all, so what is placed is
        // something else: an extra appointment after the last one, or the next
        // free position. That must be shown and confirmed, not substituted.
        if ($requestedTime !== null && $result->isPlaced()) {
            return $result->withAdjustments([
                $result->position > $placement->positionCount()
                    ? PlacementAdjustment::ExtraAppointmentOnDuty
                    : PlacementAdjustment::MovedToNextAvailable,
            ]);
        }

        return $result;
    }

    /**
     * Spec §7.7 — the Advance-window adjustment, or null.
     *
     * An Advance booking whose position starts at or after the planned end is
     * outside the duty's planned window. Staff may place one only after
     * confirming. A typed placement is judged by the time typed; one with no
     * typed time, by its position.
     */
    public function windowAdjustment(
        SessionPlacement $placement,
        PlacementResult $result,
        BookingChannel $channel,
        ?CarbonImmutable $requestedTime,
    ): ?PlacementAdjustment {
        if ($channel !== BookingChannel::Advance || $placement->plannedEnd === null || ! $result->isPlaced()) {
            return null;
        }

        $startsOutside = $this->honoursTypedTime($result, $requestedTime)
            ? $requestedTime->greaterThanOrEqualTo($placement->plannedEnd)
            : $result->position !== null && ! $placement->startsInsidePlannedWindow($result->position);

        return $startsOutside ? PlacementAdjustment::OutsideAdvanceWindow : null;
    }

    /**
     * Spec §8.3 (v10) — the adjustment to confirm when a typed time falls
     * inside an appointment that is already there: the booking goes right after
     * it and is published later than typed. Null when it lands exactly as typed.
     */
    public function overlapAdjustment(
        SessionPlacement $placement,
        PlacementResult $result,
        ?CarbonImmutable $requestedTime,
    ): ?PlacementAdjustment {
        if (! $this->honoursTypedTime($result, $requestedTime)) {
            return null;
        }

        return $placement->projectedStartAt((int) $result->sortKey, $requestedTime)->greaterThan($requestedTime)
            ? PlacementAdjustment::PlacedAfterOverlap
            : null;
    }

    /**
     * Whether the placement honours a typed time (a directed claim, an
     * insertion, or a vacated place taken at that time) — as opposed to one the
     * forward search made because the time gave no place, which carries an
     * adjustment and keeps no typed time.
     *
     * @phpstan-assert-if-true CarbonImmutable $requestedTime
     */
    public function honoursTypedTime(PlacementResult $result, ?CarbonImmutable $requestedTime): bool
    {
        return $requestedTime !== null
            && $result->isPlaced()
            && $result->sortKey !== null
            && $result->adjustments === []
            && in_array($result->route, [
                PlacementRoute::DirectedSlotClaim,
                PlacementRoute::GapInsertion,
                PlacementRoute::VacatedInsertionReuse,
            ], true);
    }

    /**
     * Spec §12.2b (v9) — the time a no-time booking was **promised**, kept as
     * its baseline so the session's delay does not move it before the clock
     * reaches it.
     *
     * A slot claim made while the session already carries delay is shown its
     * slot on the delay-adjusted timeline (`nominal + Δ`). That is stored,
     * exactly as a typed time is, so the live delay can no longer push it
     * earlier than — or later than — what the patient was told; the cascade
     * moves it only when something actually overlaps it. With no delay the
     * promise is the slot's own time, which stays derived, so a later change to
     * the template's start or duration is still followed.
     *
     * Null for placements with no slot of their own: a gap insertion, a vacated
     * insertion, an appended extra appointment.
     */
    public function promisedTimeFor(SessionPlacement $placement, PlacementResult $result): ?CarbonImmutable
    {
        if ($placement->delaySeconds <= 0
            || $result->route !== PlacementRoute::ForwardSlotClaim
            || $result->position === null
            || $result->position > $placement->positionCount()) {
            return null;
        }

        return $placement->effectiveTimeFor($result->position);
    }

    /**
     * The clock time the employee is shown, and echoes back to confirm, for a
     * placement: where a typed time would actually be published (the time
     * itself unless the appointment ahead overlaps it), and the position's own
     * published time for everything else.
     */
    public function shownTimeFor(
        SessionPlacement $placement,
        PlacementResult $result,
        ?CarbonImmutable $baselineTime,
    ): CarbonImmutable {
        $time = $baselineTime !== null && $result->sortKey !== null
            ? $placement->projectedStartAt($result->sortKey, $baselineTime)
            : $this->publishedTimeOf($placement, $result);

        // Shown in the clinic's own timezone: a baseline read back from the
        // database arrives normalised to UTC, and its clock digits would be
        // wrong to a person.
        return $this->inClinicTimezone($placement, $time);
    }

    /**
     * The time a placement without a typed baseline will publish: its slot on
     * the delay-adjusted timeline, or — for a vacated insertion, which has no
     * slot — the cascaded start of the place it takes (§8.3.2).
     */
    private function publishedTimeOf(SessionPlacement $placement, PlacementResult $result): CarbonImmutable
    {
        if ($result->route === PlacementRoute::VacatedInsertionReuse) {
            return $placement->rankStartsByKey[(int) $result->sortKey] ?? $placement->plannedStart;
        }

        return $placement->effectiveTimeFor((int) $result->position);
    }

    private function inClinicTimezone(SessionPlacement $placement, CarbonImmutable $time): CarbonImmutable
    {
        return $time->setTimezone($placement->plannedStart->getTimezone());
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
     * **A vacated extra position is reused before a new one is opened**
     * (§8.3.2, v8): an extra appointment that was cancelled leaves a place like
     * any other, and it takes its own number back.
     *
     * Reachable only when the caller permits it, which is only for staff. A
     * patient booking that exhausts the map is refused (§18.4); no client flag
     * reaches this path.
     */
    private function appendBeyondMap(SessionPlacement $placement): PlacementResult
    {
        $position = $this->openExtraPositions($placement)[0];

        return PlacementResult::slotClaim(
            PlacementRoute::ForwardSlotClaim,
            $position,
            $placement->keyFor($position),
        );
    }

    /**
     * The positions past the map a staff booking may take, in the order the
     * append path prefers them: every vacated extra position whose number is
     * free (§8.3.2, v8), then the new one after the last (§8.3.1). Never empty.
     *
     * @return list<int>
     */
    private function openExtraPositions(SessionPlacement $placement): array
    {
        $positions = [];

        foreach ($placement->vacatedExtraPositions() as $position) {
            if (! $placement->isQueueNumberTaken($position)) {
                $positions[] = $position;
            }
        }

        $positions[] = $this->nextAppendPosition($placement);

        return $positions;
    }

    /**
     * One past the highest canonical position ever claimed in the session (live
     * or vacated) or the map's own size, whichever is larger — and past the
     * highest `queue_number` the session holds, so the new position's number can
     * never meet a number an earlier booking was given.
     *
     * That last term only matters for sessions that pre-date v8: before it, a
     * booking that took over a vacated position was given a fresh number above
     * the map, and those numbers are never reissued.
     */
    private function nextAppendPosition(SessionPlacement $placement): int
    {
        $highestClaimedPosition = 0;

        foreach ($placement->claimedKeys as $key) {
            $highestClaimedPosition = max($highestClaimedPosition, intdiv($key, SessionPlacement::KEY_STEP));
        }

        return max($placement->positionCount(), $highestClaimedPosition, $placement->highestIssuedQueueNumber) + 1;
    }

    /**
     * Routes (a) and (b) of §8.3 (v10): place a booking at a typed clock time.
     * Returns null when the time yields no place — which means the caller
     * should fall back to the forward search of route (c), and show the
     * employee that this happened.
     *
     * The time is located among the appointments **as they are published**
     * (SessionPlacement::locate()), not on the planned grid: a free-looking time
     * on the screen is then free in the queue too.
     *
     *  - Inside a **vacated place**: the booking takes it (its key; its number
     *    when it has one).
     *  - Inside an **appointment**: the booking goes right after it, never in
     *    front of it, and the caller confirms the later time (§8.4a).
     *  - In **free time** between two appointments: the booking goes between
     *    them.
     *
     * "Goes right after / between" is decided the same way for each: an
     * unclaimed position lying between the two neighbours is claimed — the one
     * whose window holds the time, else the nearest, else the earliest — and
     * only when there is none is the booking squeezed in as an insertion (§8.5).
     *
     * A directed claim keeps the typed time itself as its baseline; it is not
     * rounded to a slot start. The caller has already refused a time that is
     * not in the future, so the Expected Time published for it can never be in
     * the past.
     *
     * **No label check here, and that is deliberate.** §8.4 attaches the "label
     * the booking's channel may take" condition to route (c) only; route (b) is
     * defined as the place the chosen time maps to, with no such condition. The
     * map exists to spread *automatic* placement, not to overrule an employee
     * who named a time — §9 guarantees staff may place a patient at any time.
     */
    private function claimAtRequestedTime(
        SessionPlacement $placement,
        CarbonImmutable $requestedTime,
        bool $mayReuseVacatedInsertion,
    ): ?PlacementResult {
        // Outside the duty altogether — before it starts, or after its positions
        // and everything queued on them have run out: no place to map the time
        // to, so the forward search decides and the employee is told (§8.4a).
        if ($requestedTime->lessThan($placement->plannedStart)
            || $requestedTime->greaterThanOrEqualTo($placement->endsAt())) {
            return null;
        }

        $location = $placement->locate($requestedTime);

        if ($location->isInsideVacatedPlace()) {
            $reused = $this->takeVacatedPlace($placement, (int) $location->containingKey, $mayReuseVacatedInsertion);

            if ($reused !== null) {
                return $reused;
            }
        }

        return $this->placeBetween($placement, $requestedTime, $location->placeAfter(), $location->after);
    }

    /**
     * Spec §8.3.2 — a booking typed into a vacated place takes it. A numbered
     * place hands its own number to the booking; an insertion place has none
     * and is for staff only — a patient (or a postponed patient, who always
     * receives a number, §11a.1) is never left without one.
     */
    private function takeVacatedPlace(
        SessionPlacement $placement,
        int $key,
        bool $mayReuseVacatedInsertion,
    ): ?PlacementResult {
        if ($key % SessionPlacement::KEY_STEP !== 0) {
            return $mayReuseVacatedInsertion ? PlacementResult::vacatedInsertionReuse($key) : null;
        }

        $position = intdiv($key, SessionPlacement::KEY_STEP);

        if ($position < 1 || $placement->isQueueNumberTaken($position)) {
            return null;
        }

        return PlacementResult::slotClaim(PlacementRoute::DirectedSlotClaim, $position, $key);
    }

    /**
     * The booking goes after `$after` and before `$before` (either may be
     * absent): an unclaimed position between them if there is one, otherwise an
     * insertion between them (§8.5). Null when neither neighbour exists to
     * bracket an insertion, so the caller's fallback applies.
     */
    private function placeBetween(
        SessionPlacement $placement,
        CarbonImmutable $requestedTime,
        ?int $after,
        ?int $before,
    ): ?PlacementResult {
        $position = $this->nearestUnclaimedPositionBetween($placement, $requestedTime, $after, $before);

        if ($position !== null) {
            return PlacementResult::slotClaim(
                PlacementRoute::DirectedSlotClaim,
                $position,
                $placement->keyFor($position),
            );
        }

        return $before === null ? null : $this->insertBetween($placement, $after, $before);
    }

    /**
     * Among the unclaimed positions lying strictly between two ranks, the one
     * the typed time belongs to: a position whose own window holds it, else the
     * nearest one, else — at equal distance — the earliest.
     *
     * Only a never-claimed position qualifies: a vacated one is a rank of its
     * own (§12.2a), so it is a neighbour, not something between two of them.
     */
    private function nearestUnclaimedPositionBetween(
        SessionPlacement $placement,
        CarbonImmutable $requestedTime,
        ?int $after,
        ?int $before,
    ): ?int {
        $stepSeconds = $placement->durationMinutes * 60;
        $best = null;
        $bestScore = null;

        for ($position = 1; $position <= $placement->positionCount(); $position++) {
            $key = $placement->keyFor($position);

            if (($after !== null && $key <= $after)
                || ($before !== null && $key >= $before)
                || $placement->isPositionClaimed($position)
                || $placement->isQueueNumberTaken($position)) {
                continue;
            }

            $offset = $requestedTime->getTimestamp() - $placement->effectiveTimeFor($position)->getTimestamp();
            $holdsTheTime = $offset >= 0 && $offset < $stepSeconds;
            $score = [$holdsTheTime ? 0 : 1, abs($offset), $position];

            if ($bestScore === null || $score < $bestScore) {
                $best = $position;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Route (a) of §8.3, governed by §8.5: a key strictly between the two
     * neighbours', inside the gap that follows the one ahead.
     *
     * The cap counts every key ever issued in that gap — live or vacated — and
     * a fourth is refused outright (§8.5). The new key is the midpoint of the
     * room left, so insertions keep the order of the time they were typed for;
     * with the 1000-wide gap and the cap of 3 there is always room, and when
     * there is not, silently emitting a colliding key would corrupt the
     * ordering the whole design rests on, so the request is refused instead.
     */
    private function insertBetween(SessionPlacement $placement, ?int $after, int $before): PlacementResult
    {
        $gapStart = $after === null ? 0 : intdiv($after, SessionPlacement::KEY_STEP) * SessionPlacement::KEY_STEP;
        $gapEnd = $gapStart + SessionPlacement::KEY_STEP;

        $issuedInGap = array_filter(
            $placement->claimedKeys,
            static fn (int $key): bool => $key > $gapStart && $key < $gapEnd,
        );

        if (count($issuedInGap) >= self::MAX_INSERTIONS_PER_GAP) {
            // Spec §8.5: rejected outright. Never silently placed elsewhere and
            // never force-allowed with a warning — that is the over-capacity
            // rule (§18.4), a different situation with a different answer.
            return PlacementResult::refused(PlacementRefusal::GapFull);
        }

        $lower = $after ?? $gapStart;
        $upper = min($before, $gapEnd);
        $newKey = $lower + intdiv($upper - $lower, 2);

        if ($newKey <= $lower || $newKey >= $upper) {
            return PlacementResult::refused(PlacementRefusal::GapFull);
        }

        return PlacementResult::gapInsertion($newKey);
    }

    /**
     * Route (c) of §8.3: the first available place at or after now **carrying a
     * label this booking's channel may take**, searching forward only. Every
     * patient booking takes this path.
     *
     * The label condition is §8.4 step 1 verbatim, and it is the whole reason
     * the placement map exists: without it an Advance booking takes position 1,
     * then 2, then 3, and Advance clusters at the front of the session —
     * exactly what §6.3.2 and invariant 11 exist to prevent.
     *
     * **Available** (§8.3, §8.3.2 v8) means an unclaimed position, or a place a
     * `cancelled`/`no_show`/postponed-away visit left behind. A vacated place
     * is judged by the time it would publish (its cascaded Expected Time), so
     * it is skipped once that time has gone but never merely because the grid
     * has fallen behind a running-late queue. Route (a) and route (b) are
     * untouched; they still see a vacated position as claimed.
     */
    private function claimFirstForwardPosition(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        bool $enforceAdvanceWindow,
        bool $mayReuseVacatedInsertion,
    ): PlacementResult {
        foreach ($this->walkAvailablePlaces($placement, $now, $channel, $enforceAdvanceWindow, $mayReuseVacatedInsertion) as $place) {
            return $place;
        }

        return PlacementResult::refused(PlacementRefusal::NoForwardPositionAvailable);
    }

    /**
     * Scheduling Spec v12 §8.4 — every place a booking may take on the forward
     * search, in queue order: exactly the places `claim()` considers, listed
     * rather than stopped at the first.
     *
     * The one predicate for "may a booking take this place". The automatic
     * search takes the first entry, the available-slots list is cut from it and
     * a place the employee chose must be among it — so the three cannot disagree
     * (`claimChosenPlace()`, `AvailableSlotsService`).
     *
     * @return list<PlacementResult>
     */
    public function availablePlaces(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        bool $enforceAdvanceWindow,
        bool $mayReuseVacatedInsertion,
    ): array {
        return iterator_to_array(
            $this->walkAvailablePlaces($placement, $now, $channel, $enforceAdvanceWindow, $mayReuseVacatedInsertion),
            false,
        );
    }

    /**
     * Scheduling Spec v12 §8.4 — the places offered to a **staff** booking: the
     * forward search's own (`availablePlaces()`, with no Advance-window
     * enforcement, which is for patients) and, when the booking may extend the
     * map, the extra positions past it (§8.3.1).
     *
     * @return list<PlacementResult>
     */
    public function offeredPlaces(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        bool $mayExtendBeyondMap,
        bool $mayReuseVacatedInsertion,
    ): array {
        $places = $this->availablePlaces($placement, $now, $channel, false, $mayReuseVacatedInsertion);

        if (! $mayExtendBeyondMap) {
            return $places;
        }

        foreach ($this->openExtraPositions($placement) as $position) {
            $places[] = PlacementResult::slotClaim(
                PlacementRoute::ForwardSlotClaim,
                $position,
                $placement->keyFor($position),
            );
        }

        return $places;
    }

    /**
     * Scheduling Spec v12 §8.4, route (c′) — a place the employee chose from the
     * offered list.
     *
     * Not a new placement mechanism: it is route (c) with the employee choosing
     * among the candidates rather than taking the first. The key is a lookup
     * into the set the server derives right now — never trusted, never
     * authorization — so a place taken meanwhile, one whose time has passed, one
     * the channel may not take, or a key that was never a place is refused with
     * `ChosenPlaceUnavailable`, and nothing is created.
     *
     * An extra appointment past the map carries the same confirmation a typed
     * time that lands there does (`ExtraAppointmentOnDuty`): the list shows only
     * times, so nothing else tells the employee that this one is not a regular
     * position of the day.
     */
    public function claimChosenPlace(
        SessionPlacement $placement,
        CarbonImmutable $now,
        int $slotKey,
        BookingChannel $channel,
        bool $mayExtendBeyondMap,
        bool $mayReuseVacatedInsertion,
    ): PlacementResult {
        foreach ($this->offeredPlaces($placement, $now, $channel, $mayExtendBeyondMap, $mayReuseVacatedInsertion) as $place) {
            if ($place->sortKey !== $slotKey) {
                continue;
            }

            return $place->position !== null && $place->position > $placement->positionCount()
                ? $place->withAdjustments([PlacementAdjustment::ExtraAppointmentOnDuty])
                : $place;
        }

        return PlacementResult::refused(PlacementRefusal::ChosenPlaceUnavailable);
    }

    /**
     * @return Generator<int, PlacementResult>
     */
    private function walkAvailablePlaces(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        bool $enforceAdvanceWindow,
        bool $mayReuseVacatedInsertion,
    ): Generator {
        for ($position = 1; $position <= $placement->positionCount(); $position++) {
            if ($this->positionIsTakeable($placement, $now, $channel, $enforceAdvanceWindow, $position)) {
                yield PlacementResult::slotClaim(
                    PlacementRoute::ForwardSlotClaim,
                    $position,
                    $placement->keyFor($position),
                );
            }

            if (! $mayReuseVacatedInsertion) {
                continue;
            }

            foreach ($this->takeableVacatedInsertions($placement, $now, $channel, $position) as $key) {
                yield PlacementResult::vacatedInsertionReuse($key);
            }
        }
    }

    private function positionIsTakeable(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        bool $enforceAdvanceWindow,
        int $position,
    ): bool {
        if (! $placement->isPositionAvailableForForwardSearch($position)
            || ! $this->channelMayTake($channel, $placement->labelFor($position))
            || $placement->forwardSearchStartOf($position)->lessThan($now)) {
            return false;
        }

        // A number another booking already holds can never be issued twice; a
        // place whose number is taken is skipped rather than collided with.
        if ($placement->isQueueNumberTaken($position)) {
            return false;
        }

        return ! ($enforceAdvanceWindow
            && $channel === BookingChannel::Advance
            && ! $placement->startsInsidePlannedWindow($position));
    }

    /**
     * The vacated insertion places after `$position` that are still ahead of
     * `$now`, in key order. An insertion has no label, so only a channel that
     * may take any place (Daily) can use them — the same rule an unlabelled
     * position would follow.
     *
     * @return list<int>
     */
    private function takeableVacatedInsertions(
        SessionPlacement $placement,
        CarbonImmutable $now,
        BookingChannel $channel,
        int $position,
    ): array {
        if (! $this->channelMayTake($channel, null)) {
            return [];
        }

        return array_values(array_filter(
            $placement->vacatedInsertionKeysAfter($position),
            static fn (int $key): bool => ! $placement->vacatedInsertionStartOf($key, $position)->lessThan($now),
        ));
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
}

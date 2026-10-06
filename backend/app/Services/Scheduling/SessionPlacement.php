<?php

namespace App\Services\Scheduling;

use App\Enums\DistributionLabel;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §8 — an immutable snapshot of one session's placement state,
 * as the claim logic needs to see it.
 *
 * Deliberately holds primitives rather than models: the claim decision is pure
 * arithmetic over the map, the clock, and the keys already taken, so keeping
 * the database out of it lets the rules be tested exhaustively and cheaply.
 * The caller reads the session and its visits once and hands the result here.
 *
 * Internal keys are canonical multiples of `KEY_STEP`: position `p` owns key
 * `p * 1000` (§8.2). A key that is *not* a multiple is a gap insertion sitting
 * between two positions, which is how insertions are told apart from claims
 * without storing a flag.
 */
final class SessionPlacement
{
    /** Spec §8.2 — fixed, not configurable per session. */
    public const KEY_STEP = 1000;

    /**
     * @param  array<int, DistributionLabel>  $map  1-indexed position => label
     * @param  list<int>  $claimedKeys  Internal keys ever issued in this session —
     *                                  live or vacated (`cancelled`/`no_show`/
     *                                  postponed-away). Used everywhere a key must
     *                                  never be reused: gap-cap counting, route (b)
     *                                  directed claims, and append-past-the-map
     *                                  sizing (§8.3.1).
     * @param  list<int>|null  $liveClaimedKeys  Keys held by a *live* visit only —
     *                                           `cancelled`/`no_show`/postponed-away
     *                                           excluded. Used solely by route (c)'s
     *                                           forward search (v7 §8.3), so a
     *                                           vacated position is available there
     *                                           and there only. Defaults to
     *                                           `$claimedKeys` when omitted, which
     *                                           reproduces the pre-v7 behaviour
     *                                           exactly.
     * @param  int  $highestIssuedQueueNumber  The highest `queue_number` a visit
     *                                         in this session holds now — never
     *                                         derived from `claimedKeys`. Only a
     *                                         session that pre-dates v8 can hold a
     *                                         number above its highest position
     *                                         (a vacated-slot reuse used to be given
     *                                         a fresh one), so a past-the-map append
     *                                         (§8.3.1) must clear it.
     * @param  int  $delaySeconds  The flat session delay `Δ` (Spec §12.3a, §14.2),
     *                             shared with Expected-Time derivation. A typed
     *                             clock time is mapped onto the delay-adjusted
     *                             timeline (`effectiveTimeFor()`), so it lands on
     *                             the position staff actually see on screen.
     * @param  CarbonImmutable|null  $plannedEnd  Planned end of the duty — only
     *                                            the Advance-window rule reads it.
     * @param  array<int, CarbonImmutable>  $rankStartsByKey  Each key's cascaded
     *                                                        Expected Time (Spec §12.2a),
     *                                                        so the forward search can
     *                                                        judge a vacated place by the
     *                                                        time patients are shown, not
     *                                                        the undelayed grid.
     * @param  array<int, CarbonImmutable>  $rankFinishesByKey  Each key's effective
     *                                                          finish (§12.2a): when
     *                                                          the place stops holding
     *                                                          the queue back. With
     *                                                          `$rankStartsByKey` it is
     *                                                          the window a typed time
     *                                                          is located in (§8.3).
     * @param  list<int>  $takenQueueNumbers  Every `queue_number` a visit in this
     *                                        session holds now. A vacated visit has
     *                                        released its number (Spec §8.3.2), so these
     *                                        are exactly the numbers no new occupant may
     *                                        be given.
     */
    public function __construct(
        public readonly CarbonImmutable $plannedStart,
        public readonly int $durationMinutes,
        public readonly array $map,
        public readonly array $claimedKeys = [],
        public readonly ?array $liveClaimedKeys = null,
        public readonly int $highestIssuedQueueNumber = 0,
        public readonly int $delaySeconds = 0,
        public readonly ?CarbonImmutable $plannedEnd = null,
        public readonly array $rankStartsByKey = [],
        public readonly array $takenQueueNumbers = [],
        public readonly array $rankFinishesByKey = [],
    ) {}

    public function positionCount(): int
    {
        return count($this->map);
    }

    public function keyFor(int $position): int
    {
        return $position * self::KEY_STEP;
    }

    /**
     * Spec §12.1 — `nominal_time(p) = S + (p − 1) × D`, anchored on the
     * **planned** start. Accumulated delay is applied later, when Expected Time
     * is derived; placement itself works on the undelayed schedule so that a
     * running-late session does not change where a booking lands.
     */
    public function nominalTimeFor(int $position): CarbonImmutable
    {
        return $this->plannedStart->addMinutes(($position - 1) * $this->durationMinutes);
    }

    /**
     * The position's slot start on the **delay-adjusted** timeline — the same
     * `nominal + Δ` an ordinary appointment in that position is published at.
     * Equal to `nominalTimeFor()` whenever the session carries no delay.
     */
    public function effectiveTimeFor(int $position): CarbonImmutable
    {
        return $this->nominalTimeFor($position)->addSeconds($this->delaySeconds);
    }

    /**
     * Spec §6.3.2 / §7.7 — an Advance appointment must start inside the planned
     * duty. It may run past the planned end once it has started; only the
     * *start* is constrained. Judged on the planned (undelayed) time because
     * Advance is a planning concept: delay may still push the published
     * Expected Time later, which is allowed.
     */
    public function startsInsidePlannedWindow(int $position): bool
    {
        return $this->plannedEnd === null || $this->nominalTimeFor($position)->lessThan($this->plannedEnd);
    }

    public function isPositionClaimed(int $position): bool
    {
        return $this->isKeyClaimed($this->keyFor($position));
    }

    /**
     * Whether any visit — live or vacated — has ever been issued this key.
     * A place a booking may take that is also claimed is therefore a vacated one.
     */
    public function isKeyClaimed(int $key): bool
    {
        return in_array($key, $this->claimedKeys, true);
    }

    /**
     * The last key issued in the session, live or vacated; 0 when none was.
     * Everything after it is "the end of the queue".
     */
    public function highestClaimedKey(): int
    {
        return $this->claimedKeys === [] ? 0 : max($this->claimedKeys);
    }

    /**
     * Spec §8.3, §8.3.2 (v8) — whether route (c)'s forward search may take this
     * position: unclaimed, or claimed only by a visit that is no longer live.
     *
     * Deliberately distinct from `isPositionClaimed()`, which everything else
     * (route (b) directed claims, the gap-insertion cap, §8.3.1's append
     * sizing) continues to use unchanged — this method exists solely to widen
     * where route (c) is permitted to look, never to change what counts as
     * "claimed" for any other purpose.
     */
    public function isPositionAvailableForForwardSearch(int $position): bool
    {
        $live = $this->liveClaimedKeys ?? $this->claimedKeys;

        return ! in_array($this->keyFor($position), $live, true);
    }

    /**
     * The time the forward search tests against "now" (Spec §8.4 step 1): the
     * time whoever takes this position would be shown.
     *
     * A *vacated* position publishes its rank's cascaded start (§12.2a). An
     * unclaimed one has no rank and publishes its slot on the delay-adjusted
     * timeline (§8.4a) — `nominal + Δ`, the same time `effectiveTimeFor()`
     * gives. Judging it on the undelayed grid instead skipped slots whose
     * published time was still ahead: planned 02:00, 02:16 now, 15 minutes of
     * delay, and the 02:10 slot (published 02:25) was passed over for the 02:20
     * one (published 02:35). Falls back to the delay-adjusted slot when no
     * cascaded time was supplied.
     */
    public function forwardSearchStartOf(int $position): CarbonImmutable
    {
        if (! $this->isPositionClaimed($position)) {
            return $this->effectiveTimeFor($position);
        }

        return $this->rankStartsByKey[$this->keyFor($position)] ?? $this->effectiveTimeFor($position);
    }

    /**
     * Vacated gap-insertion places sitting in the gap after `$position` —
     * keys strictly between two canonical keys that no live visit holds.
     *
     * @return list<int>
     */
    public function vacatedInsertionKeysAfter(int $position): array
    {
        $live = $this->liveClaimedKeys ?? $this->claimedKeys;

        return array_values(array_filter(
            $this->insertionKeysAfter($position),
            static fn (int $key): bool => ! in_array($key, $live, true),
        ));
    }

    /**
     * The cascaded start of a vacated gap-insertion place, or the time of the
     * position it follows when none was supplied.
     */
    public function vacatedInsertionStartOf(int $key, int $afterPosition): CarbonImmutable
    {
        return $this->rankStartsByKey[$key] ?? $this->nominalTimeFor($afterPosition);
    }

    /**
     * Vacated "extra appointment" positions past the end of the map (§8.3.1),
     * lowest first. Staff appends reuse these before opening a new one.
     *
     * @return list<int>
     */
    public function vacatedExtraPositions(): array
    {
        $live = $this->liveClaimedKeys ?? $this->claimedKeys;
        $positions = [];

        foreach ($this->claimedKeys as $key) {
            $position = intdiv($key, self::KEY_STEP);

            if ($key % self::KEY_STEP === 0 && $position > $this->positionCount() && ! in_array($key, $live, true)) {
                $positions[] = $position;
            }
        }

        sort($positions);

        return array_values(array_unique($positions));
    }

    public function isQueueNumberTaken(int $number): bool
    {
        return in_array($number, $this->takenQueueNumbers, true);
    }

    public function labelFor(int $position): ?DistributionLabel
    {
        return $this->map[$position] ?? null;
    }

    /**
     * Spec §8.3 (v10) — where `$time` falls among the published appointments.
     *
     * Windows are half-open, `[start, finish)`, so a time landing exactly on a
     * start belongs to that appointment and one landing on a finish is free
     * time. A vacated place holds a window like any other (§12.2a).
     */
    public function locate(CarbonImmutable $time): TypedTimeLocation
    {
        $timeline = $this->timeline();
        $keys = array_keys($timeline);
        $before = null;

        foreach ($keys as $index => $key) {
            ['start' => $start, 'finish' => $finish] = $timeline[$key];

            if ($time->lessThan($start)) {
                return TypedTimeLocation::freeBetween($before, $key);
            }

            if ($time->lessThan($finish)) {
                return $this->isLive($key)
                    ? $this->rightAfter($timeline, $keys, $index)
                    : TypedTimeLocation::inside($key, false, $before, $keys[$index + 1] ?? null);
            }

            $before = $key;
        }

        return TypedTimeLocation::freeBetween($before, null);
    }

    /**
     * The time falls inside the live appointment at `$keys[$index]`: the new
     * booking goes right after it (§8.3).
     *
     * Right after means the moment that appointment finishes. If a vacated place
     * holds that moment, the booking takes it. If an insertion already queued
     * behind holds it, the booking goes behind that one too — two walk-ins typed
     * for the same time keep the order they arrived in (§8.5). A numbered
     * appointment behind is never skipped: that one is pushed, as an insertion
     * always pushes (§8.5 step 4).
     *
     * @param  array<int, array{start: CarbonImmutable, finish: CarbonImmutable}>  $timeline
     * @param  list<int>  $keys
     */
    private function rightAfter(array $timeline, array $keys, int $index): TypedTimeLocation
    {
        $at = $timeline[$keys[$index]]['finish'];

        while (isset($keys[$index + 1])) {
            $next = $keys[$index + 1];
            $window = $timeline[$next];

            if ($at->lessThan($window['start']) || ! $at->lessThan($window['finish'])) {
                break;
            }

            if (! $this->isLive($next)) {
                return TypedTimeLocation::inside($next, false, $keys[$index], $keys[$index + 2] ?? null);
            }

            if ($next % self::KEY_STEP === 0) {
                break;
            }

            $index++;
            $at = $window['finish'];
        }

        return TypedTimeLocation::freeBetween($keys[$index], $keys[$index + 1] ?? null);
    }

    /**
     * The moment the duty's positions run out: the end of the last slot, or of
     * the last appointment when the queue has been pushed past it.
     */
    public function endsAt(): CarbonImmutable
    {
        $end = $this->effectiveTimeFor($this->positionCount())->addMinutes($this->durationMinutes);

        foreach ($this->timeline() as $window) {
            if ($window['finish']->greaterThan($end)) {
                $end = $window['finish'];
            }
        }

        return $end;
    }

    /**
     * When a booking placed at `$key` with the typed `$requested` time would
     * actually be published: the typed time, unless the rank just ahead is
     * still running past it (§12.2a). Never earlier than typed.
     */
    public function projectedStartAt(int $key, CarbonImmutable $requested): CarbonImmutable
    {
        $timeline = $this->timeline();
        $earliest = $requested;

        // A place that already exists (a vacated one) starts when the cascade
        // says it does; a new key starts when the rank ahead of it finishes.
        if (isset($timeline[$key])) {
            return $timeline[$key]['start']->greaterThan($earliest) ? $timeline[$key]['start'] : $earliest;
        }

        foreach ($timeline as $rankKey => $window) {
            if ($rankKey >= $key) {
                break;
            }

            if ($window['finish']->greaterThan($earliest)) {
                $earliest = $window['finish'];
            }
        }

        return $earliest;
    }

    /**
     * Every rank's published window, in queue order.
     *
     * Read from the cascade when the snapshot carries it. Without it (a bare
     * placement built from keys alone) the windows are derived the same way the
     * cascade would with nobody late: a slot at its time on the delay-adjusted
     * grid, and an insertion straight after the rank ahead.
     *
     * @return array<int, array{start: CarbonImmutable, finish: CarbonImmutable}>
     */
    private function timeline(): array
    {
        $step = $this->durationMinutes;
        $keys = $this->rankStartsByKey !== []
            ? array_keys($this->rankStartsByKey)
            : $this->claimedKeys;
        $keys = array_values(array_unique($keys));
        sort($keys);

        $windows = [];
        $previousFinish = null;

        foreach ($keys as $key) {
            $start = $this->rankStartsByKey[$key] ?? $this->derivedStartOf($key, $previousFinish);
            $finish = $this->rankFinishesByKey[$key] ?? $start->addMinutes($step);

            $windows[$key] = ['start' => $start, 'finish' => $finish];
            $previousFinish = $finish;
        }

        return $windows;
    }

    private function derivedStartOf(int $key, ?CarbonImmutable $previousFinish): CarbonImmutable
    {
        $slotted = $key % self::KEY_STEP === 0 && intdiv($key, self::KEY_STEP) >= 1
            ? $this->effectiveTimeFor(intdiv($key, self::KEY_STEP))
            : null;

        if ($slotted === null) {
            return $previousFinish ?? $this->plannedStart->addSeconds($this->delaySeconds);
        }

        return $previousFinish !== null && $previousFinish->greaterThan($slotted) ? $previousFinish : $slotted;
    }

    private function isLive(int $key): bool
    {
        return in_array($key, $this->liveClaimedKeys ?? $this->claimedKeys, true);
    }

    /**
     * Keys already sitting strictly inside the canonical gap that follows
     * `$position` — that is, the gap insertions between originally-adjacent
     * positions `$position` and `$position + 1`.
     *
     * @return list<int>
     */
    public function insertionKeysAfter(int $position): array
    {
        $low = $this->keyFor($position);
        $high = $low + self::KEY_STEP;

        $inside = array_values(array_filter(
            $this->claimedKeys,
            static fn (int $key): bool => $key > $low && $key < $high,
        ));

        sort($inside);

        return $inside;
    }
}

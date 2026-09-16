<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12 — derives Expected Time.
 *
 * ```
 * initial_expected_time(rank) = S + (rank − 1) × D
 * expected_time(rank)         = initial_expected_time(rank) + Δ
 * ```
 *
 * `S` is the session's **planned** start, never its actual one: a late doctor
 * shows up as `Δ`, not as a moved anchor, so the arithmetic stays stable.
 *
 * **Rank comes from the internal ordering key, never from `queue_number` and
 * never from Expected Time itself** (§12.7 rule 7). Position is computed first,
 * from the key; the time is computed from position, never the reverse.
 *
 * **Cancelled and no-show appointments keep their place in the ranking.** This
 * is not an oversight — it is what stops a cancellation pulling everyone behind
 * it forward (§11, §13). Their slot becomes an unfilled gap in time, exactly as
 * the queue-number sequence keeps a gap.
 *
 * **Two bases, and the later of them wins** — see forKey(), which is the entry
 * point callers should use. A claimed position carries a promised clock time
 * (§12.1); a rank carries the queue's answer. Each is right where the other is
 * not, so the published time is the maximum of the two.
 *
 * **Nothing here is stored.** Expected Time is derived on read (§12), and no
 * `published_expected_time` column exists (§20.2 F5). The never-earlier rule
 * (§12.6) holds structurally rather than by comparison against a stored value:
 * `Δ` never decreases (§12.3), a booking's rank never decreases because nobody
 * is renumbered or re-keyed and cancellations leave their slot occupied, its
 * position never moves at all, and `D` is frozen per session (§12.1). The
 * maximum of two non-decreasing terms, fed arguments that never decrease,
 * cannot produce a smaller result.
 *
 * Pure: no I/O, no storage, no ambient clock.
 */
class ExpectedTimeCalculator
{
    public function forRank(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        int $rank,
    ): CarbonImmutable {
        return $plannedStart
            ->addMinutes(($rank - 1) * $durationMinutes)
            ->addSeconds($delaySeconds);
    }

    /**
     * The end time the schedule assumed for the appointment at `$rank` — the
     * baseline §12.2 measures a completion against.
     *
     * One consultation duration after its Expected Time, so a consultation that
     * starts on time and runs for exactly `D` produces no slip at all.
     */
    public function assumedEndFor(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        int $rank,
    ): CarbonImmutable {
        return $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $rank)
            ->addMinutes($durationMinutes);
    }

    /**
     * Expected Time for one appointment — **the authoritative entry point**,
     * and the only one that knows about both of the schedule's two truths.
     *
     * A session is a clock schedule *and* a queue, and each answers a question
     * the other cannot:
     *
     *  - **The slot** (§12.1, `S + (p−1) × D` on the claimed position) is what
     *    the patient was promised. Someone booked at 12:00 holds the 12:00
     *    slot, and the eight empty positions before it are simply unbooked —
     *    they do not make the appointment earlier.
     *  - **The rank** is what the queue says. It is the only answer that can
     *    express a gap insertion, which sits *between* two positions and so has
     *    no slot of its own, and it is what correctly pushes an appointment
     *    later when someone is inserted ahead of it.
     *
     * Taking the **later** of the two satisfies both. Neither term can decrease
     * for a fixed booking — a position never moves and `Δ` never shrinks — so
     * the result cannot decrease either, and §12.6 still holds structurally
     * rather than by comparison against anything stored (§12.4, §20.2 F5).
     *
     * Using rank alone, as this did before, understated the time whenever a
     * position was claimed further ahead than the queue had yet filled: an
     * appointment holding the 12:00 slot with four people booked was published
     * as 10:00. That misled the patient, and — because §12.2 measures slip
     * against the same value — it also recorded two hours of delay when the
     * consultation finished exactly on time, inflating `Δ` for everyone behind
     * with delay that never happened.
     *
     * @param  list<int>  $orderedSortKeys  Ascending, including cancelled and
     *                                      no-show appointments (see the class note).
     * @param  int  $positionCount  `C`, the number of positions in the session's
     *                              placement map (§6.3.2).
     */
    public function forKey(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        array $orderedSortKeys,
        int $sortKey,
        int $positionCount,
    ): ?CarbonImmutable {
        $rank = $this->rankOf($orderedSortKeys, $sortKey);

        if ($rank === null) {
            return null;
        }

        $byRank = $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $rank);
        $position = $this->slotPositionOf($sortKey, $positionCount);

        if ($position === null) {
            return $byRank;
        }

        $bySlot = $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $position);

        return $bySlot->greaterThan($byRank) ? $bySlot : $byRank;
    }

    /**
     * The assumed end §12.2 measures a completion against, on the same basis as
     * the time the patient was shown. The two must agree: measuring slip
     * against a value the patient was never given is how idle time becomes
     * recorded delay.
     *
     * @param  list<int>  $orderedSortKeys  Ascending.
     */
    public function assumedEndForKey(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        array $orderedSortKeys,
        int $sortKey,
        int $positionCount,
    ): ?CarbonImmutable {
        return $this->forKey(
            $plannedStart,
            $durationMinutes,
            $delaySeconds,
            $orderedSortKeys,
            $sortKey,
            $positionCount,
        )?->addMinutes($durationMinutes);
    }

    /**
     * The map position this key owns, or null when it owns none.
     *
     * Null in two cases, and both must fall back to rank:
     *
     *  - **A gap insertion.** Its key is not a multiple of the step, because it
     *    sits between two positions (§8.5). It has no slot and no promised
     *    clock time — only a place in the queue.
     *  - **A position past the end of the map** (§8.3.1). The map's nominal
     *    times mean nothing beyond its own range: an appended walk-in is, in
     *    the specification's words, "seen after everyone already scheduled",
     *    which is the rank. Using the arithmetic slot time would tell a patient
     *    who arrived at 13:00 to a nearly empty session that they will be seen
     *    at 14:00.
     *
     * Public because `ExpectedTimeResolver` needs the same "has no slot"
     * distinction to know exactly which appointments' rank-only time is
     * eligible for its now-floor — see that class for why the floor must not
     * apply to an ordinary in-map slot.
     */
    public function slotPositionOf(int $sortKey, int $positionCount): ?int
    {
        if ($sortKey % SessionPlacement::KEY_STEP !== 0) {
            return null;
        }

        $position = intdiv($sortKey, SessionPlacement::KEY_STEP);

        return $position >= 1 && $position <= $positionCount ? $position : null;
    }

    /**
     * The 1-based rank of `$sortKey` among the session's ordered keys, or null
     * when the key is not among them.
     *
     * @param  list<int>  $orderedSortKeys  Ascending, and including cancelled and
     *                                      no-show appointments — see the class note.
     */
    public function rankOf(array $orderedSortKeys, int $sortKey): ?int
    {
        $index = array_search($sortKey, $orderedSortKeys, true);

        return $index === false ? null : $index + 1;
    }

    /**
     * Expected Time for every key in the session, keyed by sort key.
     *
     * @param  list<int>  $orderedSortKeys  Ascending.
     * @return array<int, CarbonImmutable>
     */
    public function forSession(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $delaySeconds,
        array $orderedSortKeys,
    ): array {
        $times = [];

        foreach (array_values($orderedSortKeys) as $index => $sortKey) {
            $times[$sortKey] = $this->forRank($plannedStart, $durationMinutes, $delaySeconds, $index + 1);
        }

        return $times;
    }
}

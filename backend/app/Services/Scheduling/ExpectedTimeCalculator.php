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
 * **v7 §12.2a (proposed): `forKey()`/`forRank()`/`assumedEndFor()`/
 * `assumedEndForKey()`/`rankOf()` describe the pre-v7 flat-`Δ` model.**
 * `ExpectedTimeResolver` no longer calls `forKey()` — it calls
 * `cascadingStartTimes()` instead, which replaces the flat "add one session-wide
 * `Δ` to every rank" propagation with a per-rank recurrence, so only the actual
 * chain of affected appointments shifts. These pre-v7 methods are retained
 * un-called for now, since removing them means rewriting their existing,
 * still-passing unit tests as part of a separate cleanup rather than this
 * change — see `docs/SCHEDULING_V7_IMPLEMENTATION_PLAN.md`. `forRank()` itself
 * is still live: `cascadingStartTimes()` calls it for each rank's own nominal
 * slot time.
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
     * Scheduling Spec §12.2a (v7, proposed) — the cascading recurrence.
     *
     * ```
     * finish(r) = start(r) + D
     * start(r)  = max( nominal_slot_time(r), effective_finish(r − 1) )
     * ```
     *
     * `effective_finish(r − 1)`, in priority order: the appointment's own
     * `ended_at` if it has completed; `now` if it is the current `in_progress`
     * visit and already running past its own `finish()` (reported to the exact
     * minute, no flooring — a live in-progress overrun, unlike §12.3a's
     * pre-start delay, is not a patient-facing rounding case); otherwise
     * `finish(r − 1)` itself, i.e. this same recurrence one rank earlier.
     *
     * **Only the actual chain of affected appointments shifts.** Because
     * `start(r)` takes a `max()` against the rank's own `nominal_slot_time`,
     * an appointment with enough natural slack ahead of it (an unclaimed
     * intervening position, or simply a wide gap in the placement map) absorbs
     * incoming lateness and the cascade stops there — no explicit "how far does
     * this reach" branch is needed, it falls out of the recurrence.
     *
     * **This also reproduces §12.1a's old "later of slot and rank" reconciliation,
     * without a separate rank-based formula.** Applying `finish(r) = start(r) + D`
     * uniformly to *every* rank — not only a rank that is actually running
     * late — means an appointment inserted ahead of another (a gap key with no
     * `nominal_slot_time` of its own, whose `start()` is therefore pure
     * `effective_finish(r − 1)`) still consumes one full `D` of "queue time" as
     * it passes through the chain, exactly as the old rank-based term did. A
     * separate `rank_time(r)` computation is not needed: running the recurrence
     * for every rank, whether or not anyone is actually late, already produces it.
     *
     * **The never-earlier rule (§12.6) holds for the same structural reason
     * §12.4 always gave, extended by induction.** `nominal_slot_time(r)` cannot
     * decrease (a position never moves, `D` and the flat pause/resume/pre-start
     * delay are frozen or monotonic), and `effective_finish(r − 1)` cannot
     * decrease either — `ended_at` is fixed once written, the live `now` term
     * only grows, and by induction `finish(r − 1)` cannot decrease. The maximum
     * of two non-decreasing terms is non-decreasing, for every rank in turn. No
     * "previously published" value needs to be stored or compared against, for
     * the identical reason `forRank()`'s flat model never needed one.
     *
     * @param  list<RankState>  $ranks  Ascending by internal ordering key —
     *                                  same order as `$orderedSortKeys`
     *                                  elsewhere in this class. Index 0 is rank 1.
     *                                  One entry per *place* (v8, §12.2a): rows
     *                                  sharing a key are a single rank, and a
     *                                  place nobody occupies is still a rank that
     *                                  holds one `D` until it is taken.
     * @param  int  $flatDelaySeconds  The v7-narrowed `Δ`: the frozen pre-start
     *                                 seed (§12.3a) and completed pause/resume
     *                                 interruptions (§14.2) only. Ordinary
     *                                 consultation slip is no longer accumulated
     *                                 into this value — it is expressed by the
     *                                 recurrence itself, per rank. Pre-Start
     *                                 (Decision A, 2026-09-21), the caller
     *                                 passes the session's *live* pre-start
     *                                 delay here in place of the frozen (and
     *                                 pre-Start always-zero) `accumulated_delay_seconds`
     *                                 — see ExpectedTimeResolver.
     * @param  CarbonImmutable|null  $initialEffectiveFinish  Decision A
     *                                                        (2026-09-21) — a virtual rank 0, seeding
     *                                                        `effective_finish(0)`. Pre-Start only: the
     *                                                        caller passes `plannedStart + live
     *                                                        pre-start delay`, so a directed/gap-inserted
     *                                                        rank 1 — whose own `nominal` never carries
     *                                                        Δ, per §12.2b — still sees the session's
     *                                                        live pre-start lateness the *only* way this
     *                                                        recurrence can reach it: through
     *                                                        `max(nominal(1), effective_finish(0))`,
     *                                                        exactly as any other predecessor's
     *                                                        lateness reaches rank 2 onward. Null
     *                                                        (post-Start, and the pre-v7-narrowed
     *                                                        default) reproduces today's behaviour
     *                                                        exactly — rank 1 has no predecessor.
     * @return list<CarbonImmutable> start(r) for each rank, same indexing.
     */
    public function cascadingStartTimes(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $flatDelaySeconds,
        array $ranks,
        CarbonImmutable $now,
        ?CarbonImmutable $initialEffectiveFinish = null,
    ): array {
        return $this->cascadingTimeline(
            $plannedStart,
            $durationMinutes,
            $flatDelaySeconds,
            $ranks,
            $now,
            $initialEffectiveFinish,
        )['starts'];
    }

    /**
     * The cascade of `cascadingStartTimes()` with each rank's **effective
     * finish** alongside its start: the moment the next rank can begin — the
     * recorded end of a completed appointment, `now` for a running one that has
     * overrun, otherwise `start + D`.
     *
     * Spec §8.3 (v10) locates a typed clock time among these windows, and the
     * time a placement would publish is `max(typed time, finish of the rank
     * ahead)`.
     *
     * @param  list<RankState>  $ranks  See `cascadingStartTimes()`.
     * @param  CarbonImmutable|null  $roomBusyUntil  Scheduling Spec v11 §12.2a —
     *                                               the moment before which the doctor is
     *                                               held by a consultation that occupies no
     *                                               place in the queue (a patient examined
     *                                               out of turn, `roomBusyUntil()`). No
     *                                               rank with a live patient who has not
     *                                               finished can start before it; a hole
     *                                               is not held back, because nobody is
     *                                               there to wait, and only passes on
     *                                               what the rank before it hands over.
     *                                               Null when there is no such consultation.
     * @return array{starts: list<CarbonImmutable>, finishes: list<CarbonImmutable>}
     */
    public function cascadingTimeline(
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $flatDelaySeconds,
        array $ranks,
        CarbonImmutable $now,
        ?CarbonImmutable $initialEffectiveFinish = null,
        ?CarbonImmutable $roomBusyUntil = null,
    ): array {
        $starts = [];
        $finishes = [];
        $previousEffectiveFinish = $initialEffectiveFinish;

        foreach (array_values($ranks) as $index => $rank) {
            $nominal = $this->baselineOf($rank, $plannedStart, $durationMinutes, $flatDelaySeconds);

            // Nothing starts before the rank ahead has finished — nor, for a
            // live patient who has not finished, before the doctor is free.
            $notBefore = $previousEffectiveFinish;

            if ($roomBusyUntil !== null
                && $rank->hasOpenOccupant
                && ($notBefore === null || $roomBusyUntil->greaterThan($notBefore))
            ) {
                $notBefore = $roomBusyUntil;
            }

            $start = $nominal;

            if ($notBefore !== null
                && ($start === null || $notBefore->greaterThan($start))
            ) {
                $start = $notBefore;
            }

            // Unreachable in practice — rank 1 always owns position 1 in a real
            // session (§6.3.2's map always starts at position 1) — but a null
            // here would otherwise reach addMinutes() below.
            $start ??= $plannedStart;

            $finish = $start->addMinutes($durationMinutes);

            $effectiveFinish = match (true) {
                $rank->isCompleted && $rank->endedAt !== null => $rank->endedAt,
                $rank->isInProgress && $now->greaterThan($finish) => $now,
                default => $finish,
            };

            $starts[] = $start;
            $finishes[] = $effectiveFinish;
            $previousEffectiveFinish = $effectiveFinish;
        }

        return ['starts' => $starts, 'finishes' => $finishes];
    }

    /**
     * Scheduling Spec v11 §12.2a — when the doctor is next free of consultations
     * that hold no place in the queue, or null when there are none.
     *
     * A patient examined out of turn gave up their place, so the queue's own
     * recurrence cannot see them; yet they take the room. Each such consultation
     * ends at the later of one consultation duration after it began and its real
     * end: still running, `now` (the same overrun rule an in-queue consultation
     * follows); finished, its recorded end — but never less than one duration,
     * so a quick one does not hand the waiting patients an earlier time than
     * they were shown while it was running (§12.6).
     *
     * Non-decreasing in `now` while a consultation runs and fixed once it ends,
     * and `max()` of non-decreasing terms is non-decreasing, so the never-earlier
     * rule holds without storing anything (§20.2 F5).
     *
     * @param  list<OutOfQueueConsultation>  $consultations
     */
    public function roomBusyUntil(array $consultations, int $durationMinutes, CarbonImmutable $now): ?CarbonImmutable
    {
        $busyUntil = null;

        foreach ($consultations as $consultation) {
            $assumedEnd = $consultation->startedAt->addMinutes($durationMinutes);

            $end = match (true) {
                $consultation->isInProgress => $now->greaterThan($assumedEnd) ? $now : $assumedEnd,
                $consultation->endedAt !== null && $consultation->endedAt->greaterThan($assumedEnd) => $consultation->endedAt,
                default => $assumedEnd,
            };

            if ($busyUntil === null || $end->greaterThan($busyUntil)) {
                $busyUntil = $end;
            }
        }

        return $busyUntil;
    }

    /**
     * The rank's own `nominal_slot_time`, or null for a key with no slot and no
     * requested time (an appended key whose only basis is the queue).
     */
    private function baselineOf(
        RankState $rank,
        CarbonImmutable $plannedStart,
        int $durationMinutes,
        int $flatDelaySeconds,
    ): ?CarbonImmutable {
        $flat = $rank->slotPosition === null
            ? null
            : $this->forRank($plannedStart, $durationMinutes, $flatDelaySeconds, $rank->slotPosition);

        // Spec §12.2b — a directed/gap-inserted rank's own baseline is the
        // literal requested time itself, no Δ term, under any timing. It wins
        // over the flat path, except where the same place also holds a row with
        // no literal time (v8): then the later of the two applies.
        if ($rank->requestedSlotTime === null) {
            return $flat;
        }

        if ($rank->flatBaselineAlsoApplies && $flat !== null && $flat->greaterThan($rank->requestedSlotTime)) {
            return $flat;
        }

        return $rank->requestedSlotTime;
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

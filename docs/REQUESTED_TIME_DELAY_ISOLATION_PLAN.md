# Requested-Time Delay Isolation — Diagnosis and Proposed Redline

**Status: IMPLEMENTED, on branch `feature/requested-time-delay-isolation`.** §3.2/§4 (the
baseline requested-time isolation rule), Decision A (pre-start live delay visibility), and
Decision B (same-gap spacing for colliding gap insertions) are all approved and shipped.
All six Open Questions below are resolved — see §9. Applied to
`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` as new §12.2b, v7.2, 2026-09-21. Current
approved spec version at the time of writing: **v6.5 base + v7.1 approved** (session-completion
timing, §15) **+ a v7 redline already implemented on `main`** (vacated-slot reuse §8.3, the
cascading delay model §12.2a, and the schedule-drift proposal §8.4a — see
`docs/SCHEDULING_V7_IMPLEMENTATION_PLAN.md`, merged via `36cdc12`), **+ this document's own
v7.2 amendment, now also implemented.**

> **Note (2026-10-05):** the vacated-slot reuse described above was superseded in part by Spec v8 (vacated places, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §8.3.2, §12.2a): a vacated appointment gives up its `queue_number` and the cascade ranks places, not rows. This document's requested-time rules (§12.2b) are unchanged.

> **Superseded in part by Spec v10 (2026-10-05, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §8.3, §12.2b, §12.7):** Decision B (same-gap spacing of insertion times at creation, `PositionClaimService::resolveGapInsertionTime()`, adjustment `gap_collision_shift`) is withdrawn — the cascade separates consecutive ranks by `D`, and an insertion's `requested_slot_time` is always exactly the time typed — and a typed time is no longer mapped onto the grid with `positionAt()` but located among the published appointments. The text below is the record of the 2026-09-21 decision.

> **Superseded in part by Spec v9 (2026-10-05, `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a, §12.2b):** Decision A (the live pre-start delay as a flat input to every appointment's Expected Time) is withdrawn — the start delay is now a floor (virtual predecessor) and a delayed route (c) booking keeps a stored promised time in `requested_slot_time`. The requested-time baseline rule and Decision B are unchanged. The text below is the record of the 2026-09-21 decision.

**Amended by Spec v7.5 (2026-10-03):** a directed slot claim now stores the time **exactly as typed** (it is no longer snapped to its position's grid time), and the position is found on the **delay-adjusted** timeline, so a typed time lands on the slot whose published time contains it. Decision B's same-gap spacing is unchanged, but the later time it produces is now **confirmed with the employee before anything is created**. See Spec §8.4a and §12.2b.

Working tree state at the time of writing (`git status`, `git log --oneline -15`): on
`main`, 13 commits ahead of `origin/main`. There are pre-existing uncommitted changes
**unrelated to this task** — `backend/app/Services/Availability/DailyBookingWindow.php`,
`backend/app/Services/Booking/BookingChannelResolver.php`,
`backend/app/Services/Booking/BookingService.php`, two staff JS files
(`add-patient.js`, `dashboard.js`), two of their tests, and an untracked
`Claude outputs/` directory — none of these were touched or attributed to this task.
Two **untracked diagnostic test files already exist** in the tree, written for exactly
this investigation, and their numeric scenarios are the starting point for the worked
examples below:

- `backend/tests/Feature/Sessions/DelayedSessionExpectedTimeReproductionTest.php`
- `backend/tests/Unit/Services/Scheduling/DelayedSessionCascadeDiagnosticTest.php`

Both independently derive, from the real code (not from a description of it), that the
gap is a **flat offset equal to the session's `accumulated_delay_seconds`**, applied
identically to a freshly-created appointment as to one booked weeks ago. Their own
docblocks call this "working as designed" under the *current* spec — correctly, since
today's spec never distinguishes appointments by when they were created. This document
is about specifying the **new** distinction the clinic wants.

---

## 1. Problem Statement

When a session is running late — either because the doctor started late (the frozen
pre-start seed, §12.3a) or an earlier consultation overran (§12.2a's cascade) — and
staff then (a) book a new appointment at a literal typed clock time, or (b) postpone an
existing appointment to a literal typed clock time, the appointment's Expected Time *at
the moment it is created* already has the delay that existed **before** that moment
folded into it. A staff member typing "15:45" can see "20:00" the instant they create
the booking.

**Required behavior:** the appointment's Expected Time baseline at creation should
reflect the literal requested time (subject to the existing slot-snap behavior). From
that moment on, it must behave like every other appointment — any delay occurring
**after** its creation must still cascade into it live, exactly as today. Placement
mechanics (which position/gap it claims) are unchanged; this is purely about how the
*time shown* is computed, not where the appointment sits in the queue.

---

## 2. Root Cause (verified against the current code)

Placement is, and remains, delay-blind by design — this is correct and out of scope to
change:

- [`SessionPlacement::nominalTimeFor()`](../backend/app/Services/Scheduling/SessionPlacement.php#L82) computes a position's clock time from `plannedStart` alone, with an explicit docblock note: *"placement itself works on the undelayed schedule so that a running-late session does not change where a booking lands."*
- Both [`PositionClaimService::claimAtRequestedTime()`](../backend/app/Services/Scheduling/PositionClaimService.php#L155) (route b, directed slot claim) and [`insertIntoGapAfter()`](../backend/app/Services/Scheduling/PositionClaimService.php#L310) (route a, gap insertion) use this undelayed grid to decide *where* the booking sits.

The defect is entirely downstream, in **Expected Time derivation**:

- [`ExpectedTimeCalculator::forRank()`](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php#L57-L66) computes `nominal(rank) = plannedStart + (rank-1)*D + $delaySeconds`, where `$delaySeconds` is a single session-wide scalar.
- [`cascadingStartTimes()`](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php#L269-L310) calls `forRank()` with **the same `$flatDelaySeconds` for every rank in the session**, then takes `start(r) = max(nominal(r), effective_finish(r-1))`.
- [`ExpectedTimeResolver::loadSessionState()`](../backend/app/Services/Scheduling/ExpectedTimeResolver.php#L165-L204) supplies that scalar directly from `(int) $session->accumulated_delay_seconds` — the session's **current, live** value, read fresh on every request — with no per-visit adjustment at all.
- [`RankState`](../backend/app/Services/Scheduling/RankState.php#L16-L29) carries only `slotPosition`, `isCompleted`, `endedAt`, `isInProgress` — nothing that could distinguish "this rank's visit existed before the delay accrued" from "this rank's visit was created after."

**`accumulated_delay_seconds` (Δ) has exactly two writers**, confirmed by grepping every
call site of `SessionLifecycleService::accumulateDelay()`:

```
backend/app/Services/Sessions/SessionLifecycleService.php:101  (start() — frozen pre-start seed, §12.3a)
backend/app/Services/Sessions/SessionLifecycleService.php:240  (resume() — pause/resume interruption, §14.2)
```

No third source exists. This confirms the claim in the refined proposal that Δ
decomposes exactly into these two kinds of event, each with its own real timestamp:

- The pre-start seed is frozen **once**, at `SessionLifecycleService::start()`
  ([SessionLifecycleService.php:100-101](../backend/app/Services/Sessions/SessionLifecycleService.php#L100-L101)), against `actual_started_at`.
- Each pause/resume interruption is its own `session_adjustments` row
  (`action='pause'`), with `occurred_at` (pause moment) and `resolved_at` (resume
  moment) — confirmed in
  [`SessionAdjustment::interruptionDurationInSeconds()`](../backend/app/Models/SessionAdjustment.php#L38-L45),
  which computes `resolved_at - occurred_at` per row. These rows are ordinary,
  individually queryable history — nothing about them is discarded or aggregated away
  before being added to Δ.

**`visits.booked_at`** is a real, populated column
([2026_08_11_000012_create_visits_table.php:21](../backend/database/migrations/2026_08_11_000012_create_visits_table.php#L21)),
set at creation in
[`BookingService::create()`](../backend/app/Services/Booking/BookingService.php#L127)
(`'booked_at' => $now`). `PostponementService::moveWithinTheDay()` creates its
replacement row directly (not through `BookingService`), but it is trivial for it to do
the same (see §6).

**Verified negative finding:** `requestedTime`/`targetTime` (the literal clock time
staff typed) is **never persisted anywhere**. It exists only as a transient parameter —
`BookingRequest::$requestedTime` and `PostponementRequest`'s target-time fields — used
once by `PositionClaimService::claim()` to compute a position, then discarded. No column
on `visits` holds it today. This matters directly for the gap-insertion case (§5).

---

## 3. The Proposed Rule

### 3.1 A correction to the original refined proposal's framing, found during verification (superseded — see §3.2)

The instruction that produced the previous version of this document stated the general
rule as: *"a rank's own `nominal_slot_time` should only include the portion of Δ that
had **already accrued** by the time that specific visit was created; any portion of Δ
that accrues **after** a visit's `booked_at` continues to reach it through the
cascade."*

Worked against a concrete number, that general sentence was **inverted** relative to
both the original problem statement and the same instruction's own point 1: staff books
15:45 at 14:00, when Δ is already 255 minutes and nothing further accrues afterward. If
the rule "includes whatever had already accrued by `booked_at`," the visit's nominal is
`15:45 + 255min = 20:00` — **exactly today's bug, unchanged.** That could not have been
what was wanted, and the previous version of this document corrected the reading to a
per-event, `booked_at`-relative comparison (excluding only events *after* creation).

**This has since been superseded.** The product owner reviewed that per-event
comparison and decided in favor of something simpler and more absolute — see §3.2. §3.1
is retained only as a record of why the naive framing in the original refined proposal
was backwards; nothing in this section is the rule any more.

### 3.2 The decided rule (product-owner decision — supersedes the former §3.2/§4 split)

**For any appointment created by an explicit staff-directed request** — a new booking at
a literal typed clock time, or a same-day postponement to a literal typed clock time —
**its own baseline (`nominal_slot_time`) at the moment of creation equals the literal
requested clock time itself**, snapped to whatever position it maps to exactly as
placement already does today (no change to placement mechanics, §8.3–§8.5). This applies
identically to both ways such a request can be placed:

- **Route (b), directed slot claim** — the requested time snaps to the position's own
  undelayed grid time via `SessionPlacement::nominalTimeFor()`/`positionAt()`
  (unchanged), and that snapped clock time **is** the rank's `nominal_slot_time`, with
  **no Δ term added at all.**
- **Route (a), gap insertion** — the rank has no position and therefore no grid to snap
  to (§12.1a); its `nominal_slot_time` is simply **the literal requested clock time as
  typed**, unsnapped. This is new: today a gap-inserted rank has no `nominal_slot_time`
  at all (§2, §4 below).

There is **no per-event timestamp comparison against `booked_at` any more.** The frozen
pre-start seed (§12.3a) and every pause/resume interruption (§14.2) are **never** added
to a freshly created rank's own `nominal_slot_time`, regardless of whether those events
happened before or after the moment of creation. This is a strictly simpler and more
absolute rule than §3.1's per-event version, and it resolves what was Open Question 1 in
the previous version of this document — see §9.

**The cascade recurrence itself is still untouched:** `start(r) = max(nominal(r),
effective_finish(r-1))` (§12.2a) is not modified. `effective_finish(r-1)` — the
currently-observed, real lateness of whichever appointment is immediately ahead of this
one in the queue, read live on every request — remains the **only** mechanism by which
delay reaches this appointment from the moment of its creation onward. That is what
still delivers "delay that happens after creation, or is still genuinely in effect when
this appointment's turn comes, affects it live" without needing the excluded delay to be
reintroduced through any other path.

**For an ordinary appointment placed via the forward search (route c, no requested time
— every patient booking and most staff bookings)**, nothing changes: this rule applies
only to an appointment created via an *explicit* requested clock time. A forward-search
placement continues to use the full, unchanged flat-Δ `nominal_slot_time` exactly as
`cascadingStartTimes()` computes it today.

---

## 4. Gap Insertion — now part of the main rule, not a separate harder case

A gap-inserted rank has `RankState::$slotPosition === null`
([`slotPositionOf()`](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php#L191-L200)
returns null for a non-canonical key), so today `$nominal` for that rank is `null` and
`start(r)` is pure `effective_finish(r-1)` — **it has no nominal term to exclude Δ
from**, because it never had one. §3.2's decision (option (b) of the previous version's
Open Question 2) settles this: a gap-inserted rank now **gets** a `nominal_slot_time` of
its own, equal to the literal requested clock time, precisely so it gets the same
guarantee as a directed slot claim.

This **requires a new, small, mandatory field** — the literal requested clock time is
not persisted anywhere today (verified in §2: `requestedTime`/`targetTime` is a
transient parameter, discarded after `PositionClaimService::claim()` returns). Proposed:
a nullable `visits.requested_slot_time` (or equivalent name) column, **populated only
when the caller passed an explicit, non-null `requestedTime`/`targetTime`** — i.e.,
never for an ordinary forward-search patient booking (route c), which never sends one.
For a route (b) directed slot claim, the same value is also available (it is simply the
position's own snapped grid time, already derivable from `sort_key` without a new
column) — but storing it uniformly whenever a request was explicit keeps one mechanism
for both routes rather than two, and costs nothing extra since the column is `null` for
every route-c booking.

Re-confirmed, for its now-**mandatory** status (this was previously argued only for an
optional extension):

- **§20.2 F5 ("no stored Expected Time")** — this field is not an Expected Time. It is a
  single clock-time **input** to a derivation — architecturally identical to
  `plannedStart` or `D`, both of which are already stored inputs to the same formula.
  The derivation (`max(nominal, effective_finish)`, plus everything else the cascade
  does) still runs fresh on every read; nothing about the *result* is cached or trusted
  as final. `§20.2 F5` forbids storing the **output** of Expected-Time derivation, not an
  input to it.
- **CLAUDE.md §6 / spec §12.7 rule 9 ("`appointment_time` must never become a hidden
  source of truth")** — this field must never be read by anything that decides
  ordering, capacity, or placement. It is consumed **only** by the Expected-Time
  calculator, strictly after placement has already happened via the unrelated,
  already-approved `sort_key`/`queue_number` mechanism (§5, §8). It has no bearing on
  which position or gap key an appointment receives — that is decided first, by
  `PositionClaimService`, exactly as today, and this field only feeds the Expected-Time
  formula for the result. This must be documented plainly wherever the column is defined
  (migration comment, model docblock), precisely so a future editor is not tempted to
  read it for anything ordering-related.

---

## 5. Worked Examples

Both examples use a session with planned start `08:00`, `D = 15` minutes, and a session
that started late **and** had one resolved pause, so Δ has both component kinds, per
the task's requirement:

- Session started at `09:30` → frozen pre-start seed = `floor(90/5)*5 = 90` minutes (§12.3a).
- Later, staff paused the session `11:00–11:20` (a genuine interruption, §14.2) → +20 minutes, resolved.
- At `11:20`, Δ = `90 + 20 = 110` minutes, and nothing else has happened.

### 5.1 Directed slot claim landing on an earlier free slot

Staff, at `11:25` — **after both the pre-start seed and the pause have already
resolved** (`Δ = 110min` fixed) — types a requested time of `10:30` for a brand-new
patient. `positionAt(10:30)` (elapsed = 150 min from `08:00`, `floor(150/15)=10`)
resolves to position 11, whose undelayed nominal clock time is `08:00 + 10*15min =
10:30` exactly (illustrating the same "snap to the position's own nominal time"
behavior the task's `10:30 → 10:26` example shows for a session where the grid does not
land exactly on the typed minute; the snap mechanism itself is unchanged by this
proposal). Position 11 is unclaimed → route (b), directed slot claim, `sort_key =
11000`.

| | Today | Decided rule |
|---|---|---|
| `nominal(11)` | `10:30 + Δ(110min) = 12:20` | `10:30` — the literal requested time, snapped to position 11's grid time (which happens to coincide exactly here); **no Δ term at all, regardless of timing** |
| **Published Expected Time** | **12:20** | **10:30**, unless an appointment genuinely ahead of this one in the queue is *itself* running past `10:30` (`effective_finish(r-1) > 10:30`), in which case `max()` raises it |

This is the change from the prior, per-event-timestamp draft: under §3.1's superseded
rule this case showed **no change** (both delay events predated `booked_at`, so both
were included). Under the decided rule, **it always shows the literal requested time**,
full stop — the product owner's decision explicitly removes the "delay already happened
before you booked, so you should have known" carve-out that the prior draft preserved.

### 5.2 Booking made mid-delay (the case that originally motivated the fix)

Same session, staff type `10:30` at `09:35` — five minutes after Start (`09:30`), before
the pause has happened.

| | Today | Decided rule |
|---|---|---|
| `nominal(11)` | `10:30 + Δ_current` — read live, so a render after `11:20` (once the pause resolves) shows `10:30 + 110min = 12:20` | `10:30` — identical to §5.1's result; the decided rule makes no distinction based on when the booking happened relative to the delay events |
| **Published Expected Time** | **12:20** (rendered after the pause resolves) | **10:30**, unless `effective_finish(r-1)` from a genuinely-overrunning predecessor raises it |

Under the decided rule, §5.1 and §5.2 converge to the same outcome — timing relative to
`booked_at` no longer matters at all, which is the point of the simplification (and the
reason §9 Q1 is now resolved rather than open).

### 5.3 Gap insertion — now changes, unlike the prior draft

Two already-claimed, not-yet-seen appointments sit at positions 20 (`nominal =
08:00+19*15 = 12:45`) and 21 (`13:00`), both booked well in advance via the ordinary
forward search (route c) — **unaffected by this proposal**, so both still show the full
flat-Δ value: `12:45+110=14:35` and `13:00+110=14:50` respectively.

Staff insert a new walk-in, explicitly requested at `12:52` — it falls inside position
20's claimed window, so it gap-inserts via route (a), `insertIntoGapAfter(20)`.

| | Today | Decided rule |
|---|---|---|
| `nominal` for this rank | `null` — no slot of its own | **`12:52`** — the literal requested time, unsnapped (§4), stored in the new `requested_slot_time` field at creation |
| `effective_finish(20)` | position 20's own `finish` = `14:35 + 15min = 14:50` (still not examined, pure projection) | unchanged: `14:50` |
| `start(r) = max(nominal, effective_finish(20))` | n/a (no nominal term existed) | `max(12:52, 14:50) = 14:50` |
| **Published Expected Time** | **14:50** | **14:50 — unchanged in this particular scenario, because position 20 genuinely has real projected lateness ahead of it that the `max()` correctly still enforces** |

**This is an important, non-obvious result: giving the gap-inserted rank its own
literal-time `nominal` does not mean it is always published at that literal time.** The
`max()` against `effective_finish(r-1)` still wins whenever the appointment immediately
ahead of it in the queue is itself running (or projected to run) later — exactly the
"still cascades live" requirement. The fix changes what floor a gap insertion *starts*
from, not the ceiling `effective_finish` can still impose. Contrast with a gap insertion
into a **lightly-loaded** gap — e.g. the same request landing after a position whose own
`effective_finish` is still only `13:00` (no genuine overrun ahead of it): there,
`max(12:52, 13:00) = 13:00`, still not the literal `12:52`, because `12:52` falls before
that neighbor's own finish — a `12:52` request landing before an appointment that
finishes at `13:00` cannot jump ahead of it. Only when the immediately-preceding
appointment's real `effective_finish` is *itself* before the requested time does the gap
insertion publish exactly the literal requested time.

**Note (§9 Q6):** if staff had instead gap-inserted a *second* walk-in into the same
gap, also requesting `12:52` or `12:53`, nothing in the current mechanism would prevent
the two from publishing identical or near-identical Expected Times — the `max()` above
protects against an unrealistically early time relative to the neighbour ahead, but not
against two gap-inserted siblings colliding with *each other*. This is the still-open
gap Q6 identifies; it is not resolved by this example.

---

## 6. Invariant-by-Invariant Impact

| Invariant | Impact |
|---|---|
| **§12.6 / never-earlier, general** | Holds structurally for a fixed booking after its own creation: `nominal(r)` for a directed/gap-inserted rank is fixed at creation (the literal requested time never changes retroactively) and `effective_finish(r-1)` remains non-decreasing per §12.2a's existing proof, so `start(r) = max(...)` cannot decrease for that visit over time. This is the first time a rank's own baseline is **visit-specific** rather than session-wide, which is new and **must be re-verified explicitly by an added property test** (§8), not assumed to inherit the existing proof written for a single session-wide scalar. |
| **`PostponementService::assertNotEarlier()`** ([PostponementService.php:531-542](../backend/app/Services/Sessions/PostponementService.php#L531-L542)) | **RESOLVED (product-owner decision, §9 Q3): unchanged, and this is intentional, expected, everyday behavior, not a conflict.** Worked numerically: appointment X sits at position 30 (nominal `08:00+29*15=15:15`), booked long in advance via the forward search, so it is unaffected by §3.2 and its published time today is `15:15+Δ = 15:15+110min = 17:05`. Staff attempt to postpone X, same day, to `16:00`. Under the decided rule, the new row's `nominal` = the literal `16:00` — which is earlier than X's currently-published `17:05` — so `assertNotEarlier()` **correctly rejects the request**: X's patient already holds a real promise of `17:05`, and a postponement that cannot clear that promise is, by definition, asking to break it. The employee must choose a later time than `17:05` for this specific patient — the rejection is the system doing exactly what §11a.3 rejection 1 and §12.6 require. This will fire more often than before (any same-day postponement request that lands earlier than the target visit's current published time, which is common in a delayed session), but this is now understood as **correct, frequent, expected behavior**, not friction to be engineered around. See §9 Q3 for the one concrete follow-up this raises: the rejection must clearly communicate the current published time so staff can retry successfully — verified in §9 Q3 below. |
| **§8.5 gap-insertion cap (3 per gap)** | Untouched — §3.2/§4 change what Expected Time a gap insertion computes, not whether it is permitted; the cap is enforced entirely in `PositionClaimService::insertIntoGapAfter()`, upstream of and independent from Expected-Time derivation. |
| **§8.4a schedule-drift proposal** | Untouched — it governs whether a requested *position* has already elapsed (a placement-time decision, before any Visit exists), fully independent of how Expected Time is later derived for the resulting visit. |
| **§12.3a pre-start seed** | Its accrual/freeze mechanism (`SessionDelayService`) is **fully unchanged**; the decided rule changes only whether a directed/gap-inserted rank's *own* `nominal_slot_time` ever includes it — it never does, resolving the former Open Question 1 outright (§9). |
| **§14.2 pause/resume** | Same: `interruptionSeconds()`/`accumulateDelay()` are fully unchanged; a directed/gap-inserted rank's own `nominal_slot_time` never includes any pause contribution either, with no timing exception. |
| **Queue-number / `sort_key` stability, "no patient is ever renumbered"** | Untouched. Nothing in §3.2/§4 writes a key, a number, or reorders anyone — this is purely a change to the read-time Expected-Time formula plus one new, purely-informational column. |
| **`visits.is_over_capacity` snapshot semantics** | Unaffected — unrelated column, unrelated computation, not touched by this change. |
| **Monotonicity suite (§21.4-style)** | `CascadingStartTimesTest.php` and `DelayAccumulationTest.php` currently exercise a single session-wide `$flatDelaySeconds`. Both need new cases where a directed/gap-inserted rank's `nominal` is its own literal requested time while a neighbouring forward-search rank's `nominal` still carries the full flat Δ, in the same cascade run — the property test must assert monotonicity per visit across reads, not just internal consistency across ranks in one snapshot. |

---

## 7. File-by-File Change List (descriptions only — no code)

| File | Change |
|---|---|
| `backend/database/migrations/xxxx_add_requested_slot_time_to_visits_table.php` | **New, now mandatory** (§4): nullable `requested_slot_time` datetime column on `visits`, populated only when the creating request carried an explicit `requestedTime`/`targetTime`. This is the one piece of new persisted state this design needs — the simplified §3.2 rule, unlike the superseded per-event draft, needs **no** `booked_at`-vs-`actual_started_at`/`session_adjustments` comparison at all, so the query surface this change needs is smaller than the previous draft, not larger, despite the new column. |
| `backend/app/Services/Scheduling/RankState.php` | Add an explicit `?CarbonImmutable $requestedSlotTime` (or equivalent) alongside the existing `$slotPosition` — the value `ExpectedTimeCalculator::cascadingStartTimes()` should use as this rank's `nominal_slot_time` when present, in place of `forRank()`'s flat-Δ computation. |
| `backend/app/Services/Scheduling/ExpectedTimeCalculator.php` | `cascadingStartTimes()`: for a rank whose `RankState` carries a `requestedSlotTime`, `nominal = requestedSlotTime` directly (no `forRank()` call, no Δ term at all); otherwise unchanged — `forRank()` with the full flat Δ, exactly as today, for every forward-search (route c) rank. `forRank()` itself is untouched. |
| `backend/app/Services/Scheduling/ExpectedTimeResolver.php` | `loadSessionState()` additionally selects `visits.requested_slot_time` and `sort_key` (already selected) to decide, per visit, whether it is a directed/gap-inserted rank (`requested_slot_time IS NOT NULL`, or — for a route (b) directed claim specifically — derivable from `slotPositionOf()` already being non-null, so only the **gap-insertion** case strictly needs the new column read; a directed slot claim's literal time already equals its position's own grid time and needs no separate column read at all, though storing it uniformly per §4 keeps the two routes' handling symmetric in code). This is **simpler** than the superseded draft: no join/lookup against `session_adjustments` or `actual_started_at` is needed any more. |
| `backend/app/Services/Booking/BookingService.php` | `create()`: when `$request->requestedTime !== null`, additionally set `'requested_slot_time' => $request->requestedTime` on the new `Visit` (§4). |
| `backend/app/Services/Sessions/PostponementService.php` | `moveWithinTheDay()`'s direct `Visit::create()` gains `'requested_slot_time' => $requestedTime` (already computed in that method) alongside its existing fields; it must also start setting `'booked_at' => $now` explicitly, which it currently omits — a real, separate small gap this proposal surfaces, unaffected by Q3's resolution (§9). `moveToAnotherDay()` already routes through `BookingService::create()`, so it needs no separate change. |

---

## 8. Test Plan

Referencing existing patterns in the repository:

- `tests/Unit/Services/Scheduling/CascadingStartTimesTest.php` — new cases: a
  `RankState` carrying `requestedSlotTime` publishes exactly that literal time when no
  predecessor overruns it (§5.1/§5.2); the same rank is correctly raised by
  `max()` when `effective_finish(r-1)` from a genuinely-overrunning predecessor exceeds
  it (§5.3's "still capped by the neighbour" case); a mix of directed and forward-search
  ranks in the same cascade run, confirming each uses its own basis independently.
- `tests/Feature/Sessions/DelayAccumulationTest.php` — a directed booking made at any
  point in a session with nonzero Δ (pre-start seed, a resolved pause, or both)
  asserting its Expected Time is exactly the literal requested time regardless of
  timing relative to those events — this replaces the superseded draft's
  timing-dependent assertion entirely, since timing no longer matters under the decided
  rule.
- `tests/Feature/Sessions/DelayedSessionExpectedTimeReproductionTest.php` and
  `tests/Unit/Services/Scheduling/DelayedSessionCascadeDiagnosticTest.php` — the two
  diagnostic files already in the tree should be **promoted into permanent regression
  coverage** once the fix lands: update the assertions in the affected tests (they
  currently assert the buggy `20:00`/`16:15` outcomes as "working as designed," which
  will become false once this fix ships) to assert the corrected values, and keep the
  rest as-is since they remain valid characterizations of placement being delay-blind.
- New: `tests/Feature/Booking/GapInsertionRequestedTimeTest.php`-shaped coverage — a
  gap-inserted appointment's Expected Time equals the literal requested time when its
  predecessor has no genuine overrun, and is correctly raised to the predecessor's
  `effective_finish` when it does (§5.3's two contrasting sub-cases).
- New: `tests/Feature/Sessions/PostponementRejectedWhenEarlierTest.php`-shaped
  coverage confirming the **resolved** Q3 behavior explicitly: a same-day postponement
  whose literal requested time is earlier than the target visit's currently-published
  Expected Time is rejected with `POSTPONE_WOULD_MOVE_EARLIER`, and the exception
  payload carries the visit's actual `published_expected_time` — this is now
  regression coverage for intended behavior, not a defect reproduction.
- New: `tests/Feature/Sessions/FreshQueueFrontDelayVisibilityTest.php`-shaped
  coverage for the narrowed, self-correcting window in §9 Q5/§9.1(b) — a session where
  the front of the queue consists
  entirely of not-yet-examined directed/gap-inserted bookings, asserting the currently
  understood, accepted behavior explicitly (Expected Times reflect only literal
  requested times and real `effective_finish` propagation, with no Δ contribution)
  rather than leaving it as an implicit, untested consequence.
- New: coverage for §9 Q6 (gap-insertion tie/spacing) is **not yet specifiable** — it
  depends on which resolution the product owner picks; once decided, add a test
  asserting either the chosen enforcement (e.g. a shift-later-by-`D` remedy) or an
  explicit assertion that collision is accepted as out of scope.
- `tests/Unit/Services/Scheduling/ExpectedTimeCalculatorTest.php` — `forRank()` itself
  is unchanged, so its existing tests should not need edits; confirm this holds once
  `RankState`/`cascadingStartTimes()` gain the `requestedSlotTime` branch.
- A property/monotonicity test (§21.4-style) — extend or add one that asserts, across a
  randomized mix of forward-search and directed/gap-inserted bookings plus randomized
  delay events, that no visit's Expected Time ever decreases at any later read — this is
  the correctness property this whole change rests on and does not yet have first-class
  coverage.

---

## 9. Open Questions for the Product Owner (per CLAUDE.md §7 — not resolved here)

1. **RESOLVED — pre-start seed for a booking made after Start.** The product owner
   decided the rule should be absolute, not timestamp-dependent: a directed/gap-inserted
   rank's own `nominal_slot_time` **never** includes the frozen pre-start seed, under
   any timing. §3.2 implements this. (The former version of this question, arising from
   the superseded per-event draft, is moot — that draft is no longer the rule.)
2. **RESOLVED — gap insertion scope (§4).** Option (b): gap insertion gets the same
   guarantee as a directed slot claim, via the new `requested_slot_time` column, applied
   identically to fresh bookings **and** to `PostponementService::moveWithinTheDay()`'s
   same-day gap-insertion path (§7). This is no longer a separate, optional case — §4
   states it as part of the main rule.
3. **RESOLVED — `assertNotEarlier()` resolution (§6, PostponementService row).**
   Product-owner decision: `PostponementService::assertNotEarlier()` is **not modified**
   and continues to compare a postponement's newly computed Expected Time against the
   affected visit's **currently published** Expected Time, exactly as today (§11a.3
   rejection 1). If a same-day postponement's literal requested time computes to earlier
   than that, it is rejected outright — this is deliberate, correct, and will now be
   common in a delayed session, not a narrow edge case. This is, in substance, what the
   previous version of this document called option (b), but it is adopted as the
   intended outcome rather than a fallback: **the postponement rule's job is to protect
   a promise already made to a specific patient**, and the fact that the *literal
   requested time itself* (excluding Δ, per §3.2) would be earlier than that promise
   does not change what the patient was already told.

   **Verified requirement: the rejection must clearly communicate why, so staff can
   retry successfully.** Checked
   [`PostponeWouldMoveEarlierException::forVisit()`](../backend/app/Exceptions/Postponement/PostponeWouldMoveEarlierException.php#L23-L33):
   the payload already carries `visit_id`, `published_expected_time`, and
   `proposed_expected_time` alongside a clear Arabic message
   ("لا يمكن تقديم موعد المريض إلى وقت أبكر من الوقت المعلن له" — "the patient's
   appointment cannot be brought forward to a time earlier than the one already
   published to them"), and `STAFF_API_DOCS.md` §7.7 documents the `409
   POSTPONE_WOULD_MOVE_EARLIER` error code and its condition explicitly. **The API
   contract already carries everything a UI needs** (the exact currently-published time
   is in `published_expected_time`) to tell staff "this patient is already promised
   17:05 — choose a time after that."

   **However, the staff web UI does not yet do so.** Grepped
   `backend/public/js/staff/dashboard.js` and `add-patient.js`: dashboard.js has
   explicit, structured handling for some error codes (e.g. `CURRENT_PATIENT_EXISTS`,
   [dashboard.js:375](../backend/public/js/staff/dashboard.js#L375), which reads
   `error.details` to build a specific dialog), but **no code path references
   `POSTPONE_WOULD_MOVE_EARLIER` or `published_expected_time` at all** — a rejection
   today almost certainly falls through to a generic toast of the raw Arabic message,
   without surfacing the specific published time the employee needs to pick a valid
   retry. **This is now a small, separate, real UX follow-up this decision surfaces —
   description only, no code proposed here:** the staff web postponement flow should
   read `error.details.published_expected_time` on a `409
   POSTPONE_WOULD_MOVE_EARLIER` response and display it explicitly (e.g. "this patient
   is already promised {time}; choose a later time"), the same way `dashboard.js`
   already does for `CURRENT_PATIENT_EXISTS`. This should be scoped and tracked
   separately from the backend change in §7, since it is now much more likely to be hit
   in ordinary use.
4. **RESOLVED — Retroactive scope.** Confirmed as the intended, forward-only scope: no
   backfill is expected or possible. An existing directed booking created before this
   change shipped has no value in `requested_slot_time` (the column did not exist at
   creation time) and its Expected Time is simply unaffected — it continues to use the
   full flat-Δ `forRank()` path exactly as before, indistinguishable from an ordinary
   route c appointment until it is superseded by a new booking or postponement made after
   this change. This was the original text below, restated as resolved rather than a
   question: Does this apply only to bookings/postponements
   created *after* this change ships, or is there any expectation about a directed
   booking that already exists, created under the old (buggy) behavior? Unlike the
   superseded per-event draft, this is now **only actionable via the new
   `requested_slot_time` column** — an existing visit has no value in that column
   (it did not exist at creation time), so an existing directed booking's Expected Time
   **cannot** retroactively change under the decided rule without a backfill (there is
   no live-`booked_at`-based recomputation any more, since §3.2 no longer reads
   `booked_at` at all). This is a **materially different answer than the superseded
   draft gave**: under that draft, every existing visit's Expected Time would have
   silently changed the moment the fix shipped (a live derivation with no new column);
   under the decided rule, **no existing visit is affected at all** unless a deliberate
   backfill populates `requested_slot_time` for pre-existing directed bookings from
   some other historical record — and no such record currently exists (§2's negative
   finding: the literal requested time was never persisted before now). **Recommend
   confirming explicitly that no backfill is expected or possible**, and that this is
   acceptable as a forward-only fix.
5. **RESOLVED, and superseded in part by Decision A (2026-09-21) — the front-of-queue
   "no delay-bearing predecessor" case.** §9.1(a)'s "out of scope" conclusion for the
   pre-Start half is **withdrawn a second time**: the product owner decided the
   session's live pre-start delay should reach per-appointment Expected Time directly,
   not stay pinned at nominal until Start (Decision A — see §12.2b's redline, §10). This
   is a deliberate, larger behavioral reversal than this document originally
   contemplated for Q5, and it supersedes §9.1(a)'s finding that "no virtual predecessor
   is needed." One now exists (a virtual rank-0 predecessor, `effective_finish(0) =
   plannedStart + live pre-start delay`), specifically so a directed/gap-inserted rank 1
   sees the same live delay an ordinary rank 1 now sees through the substituted flat term.
   The post-Start half's finding stands unchanged from §9.1(b): real but narrow,
   self-correcting, no new mechanism needed. The separate gap found during this
   investigation (gap-inserted literal times having no collision protection) is Q6,
   immediately below.
6. **RESOLVED (Decision B, 2026-09-21) — minimum-separation/tie protection for
   gap-inserted literal times.** Found during the re-investigation of Q5 (§9.1(b')): spec
   §12.7 rules 1 ("no ties") and 3 ("at least `D` apart") have **no runtime enforcement
   anywhere in the current code**. §4's new `requested_slot_time` mechanism removes the
   accidental protection a gap-inserted rank previously had (no `nominal_slot_time` of
   its own to collide with anything) — two gap-inserted appointments in the same gap
   (3-per-gap cap, §8.5) could otherwise be given identical or near-identical literal
   times. **Decision: shift the colliding insertion's own baseline later, at creation
   time, scoped to that one gap only** — `PositionClaimService::resolveGapInsertionTime()`
   iteratively clears every existing sibling in the gap by at least `D`, mirroring §12.7
   rule 1's own stated remedy. Chosen over a live, read-time computation specifically so
   an already-published Expected Time cannot itself move later purely because a *later*
   sibling is subsequently inserted into the same gap — that would be a new, unwanted
   way for Expected Time to shift without §12.5's usual triggers. No session-wide check
   was added; no realistic session-wide collision risk was found that the same-gap scope
   leaves uncovered. See §12.2b's redline (§10) for the full text.

### 9.1 Investigation: pre-Start and post-Start delay visibility for a fresh directed/gap-inserted rank

**(a) Pre-Start: no "virtual predecessor" is needed, because none exists today for
*any* appointment — this is out of scope, not a gap.**

Re-read `SessionDelayService::preStartDelayMinutes()`
([SessionDelayService.php:37-46](../backend/app/Services/Sessions/SessionDelayService.php#L37-L46))
and `ExpectedTimeResolver::forVisit()`
([ExpectedTimeResolver.php:59-123](../backend/app/Services/Scheduling/ExpectedTimeResolver.php#L59-L123))
fresh. Confirmed: `preStartDelayMinutes()` is genuinely live and growing while the
session is unstarted — but **`ExpectedTimeResolver` never calls it.** Before Start,
`loadSessionState()` reads `(int) $session->accumulated_delay_seconds` directly off the
session row ([ExpectedTimeResolver.php:200](../backend/app/Services/Scheduling/ExpectedTimeResolver.php#L200)),
which is **0** for every visit in an unstarted session — nothing writes to that column
before `SessionLifecycleService::start()` freezes it. This is not an oversight: it is
the documented, approved design the pre-existing diagnostic test asserts directly —
[`test_expected_time_does_not_move_pre_start_even_as_real_delay_accrues`](../backend/tests/Feature/Sessions/DelayedSessionExpectedTimeReproductionTest.php#L291-L311)
proves that an **ordinary** (forward-search, non-directed) appointment's published
Expected Time stays pinned at its nominal, undelayed time through 4h15m of pre-start
wait, and the resolver's own class docblock (§21.10 note,
[ExpectedTimeResolver.php:98-106](../backend/app/Services/Scheduling/ExpectedTimeResolver.php#L98-L106))
states explicitly that the client is expected to combine the appointment's nominal time
with the session's separately-broadcast `delay_minutes`/`SessionDelayTicked` figure —
per-appointment Expected Time is deliberately **not** the channel for pre-Start delay at
all, for any appointment, directed or not.

**Conclusion:** there is no "virtual predecessor" mechanism today because the design
never needed one — pre-Start delay visibility is handled entirely client-side, uniformly
for every appointment. Building one specifically for directed/gap-inserted ranks would
not close a gap this proposal introduces; it would be a **new, much larger feature**
(making per-appointment Expected Time pre-Start-delay-aware at all, for every
appointment type) that is out of scope for this change and would need its own
product-owner decision and its own spec amendment, entirely independent of §3.2/§4. This
document does not propose it.

**(b) Post-Start: real, but narrower than previously described — self-correcting within
roughly one consultation duration.**

Re-read `SessionLifecycleService::start()`
([SessionLifecycleService.php:64-118](../backend/app/Services/Sessions/SessionLifecycleService.php#L64-L118))
and `ExpectedTimeCalculator::cascadingStartTimes()`
([ExpectedTimeCalculator.php:269-310](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php#L269-L310))
fresh, specifically for the case the previous version of this document described (a
chain of not-yet-examined directed bookings at the front of the queue). Two facts
narrow it substantially:

1. **`start()` itself calls `admitNextEligibleVisit()` synchronously**
   ([SessionLifecycleService.php:107](../backend/app/Services/Sessions/SessionLifecycleService.php#L107)),
   which admits the lowest-`sort_key` eligible (`booked`/`deferred`/`called`) visit into
   `in_progress` with `started_at = now` **at the instant Start is pressed**. So the
   session is never actually in a state where nothing is in progress and Start has
   already happened — except the degenerate case of a session with literally zero
   visits at Start time.
2. **If that admitted rank's own predecessor chain is grounded in a real, Δ-inclusive
   appointment** (any ordinary forward-search booking anywhere before it in queue
   order, examined or not — an ordinary rank's `nominal` already includes Δ per
   `forRank()`, unaffected by §3.2), **Δ propagates correctly into every later rank
   regardless of whether some of those later ranks are directed/gap-inserted**, because
   `effective_finish` only cares about the immediately preceding rank's value, not
   whether that rank is itself Δ-inclusive.

The **only** case where Δ is genuinely invisible is narrower than previously stated:
**rank 1 of the entire session — the single earliest position in queue order — is
itself a directed/gap-inserted booking**, so there is no predecessor of any kind, real
or projected, to carry Δ forward through. Even here, per
`cascadingStartTimes()`'s `effective_finish` priority order
([ExpectedTimeCalculator.php:299-303](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php#L299-L303)),
the moment that rank is `in_progress` (which it already is, from `admitNextEligibleVisit()`
at Start) **and** real elapsed time exceeds its own literal-time-based projected finish
(`nominal(1) + D`), case 2 takes over and the term becomes `now` — genuine, Δ-reflecting
wall-clock time. Since `nominal(1)` is bounded below by `now`-at-creation (the
not-in-past guard) and `D` is typically short (10-20 minutes in this domain), this
window is **self-correcting within roughly one consultation duration** of the exam
actually starting, not open-ended as the previous version implied.

**Conclusion:** this is a real, narrow, and self-correcting window — not a lasting blind
spot — and this document now considers it **substantially resolved by existing
mechanisms** (`admitNextEligibleVisit()`'s automatic admission at Start, plus case 2's
live `now` term), rather than an accepted limitation needing a deliberate design
decision. No new mechanism is proposed for it.

**(b') A separate, genuinely new gap found during this investigation: no
minimum-separation/tie protection for gap-inserted literal times.**

Grepped the scheduling and session services for any enforcement of spec §12.7 rules 1
and 3 ("two appointments must never have the same Expected Time" / "must be separated
by at least `D`") — **no such enforcement exists anywhere in the current code.** Today
this is harmless for a gap insertion specifically because a gap-inserted rank has no
`nominal_slot_time` of its own at all (§2) — its published time is purely
`effective_finish(r-1)`, which is a single value per predecessor and cannot collide with
anything by construction. **§4's new mechanism changes this**: two different gap
insertions into the same or adjacent gaps (up to 3 per gap, §8.5) can now each carry
their own literal `requested_slot_time`, with **no guarantee they differ, or differ by
at least `D`** — two members of staff (or one, twice) could type the same or
near-identical literal times for two different gap-inserted patients in the same
session. This is a **genuinely new reachable gap introduced by §4**, not something
already covered by an existing mechanism — see **Open Question 6** below, which this
document does not resolve.

---

## 10. Spec Redline (applied to `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` as §12.2b, v7.2)

*Applied verbatim (plus the Decision A/B additions below, which the version actually
shipped in the spec includes) as new §12.2b, inserted immediately after §12.2a, in the
same style as the existing v7 redline. All six Open Questions in §9 are now resolved —
this section is no longer a draft.*

> ### 12.2b Requested-time baseline for directed and gap-inserted appointments — v7.2, approved and implemented 2026-09-21
>
> *(New. Approved by the product owner in full, including the `assertNotEarlier()`
> interaction (§9 Q3), Decision A (pre-start live delay visibility, §9 Q5) and Decision B
> (same-gap spacing, §9 Q6). Addresses a
> gap in §12.2a: the flat `Δ`-contributing components — the §12.3a
> pre-start seed and §14.2 resolved pause/resume durations — are, as specified, added
> uniformly to `nominal_slot_time(r)` for every rank, including one created by an
> explicit staff-directed request after some of that `Δ` had already accrued. A staff
> member typing a literal clock time has no reason to expect it inflated by delay that
> predates their request.)*
>
> **For any appointment placed via an explicit requested clock time** — a directed slot
> claim (§8.4, route b) or a gap insertion (§8.5, route a), whether from a new booking or
> a same-day postponement — **its own `nominal_slot_time(r)` is the literal requested
> clock time itself**, snapped to the claimed position's own grid time for a directed
> slot claim (unchanged from today's placement arithmetic), or used exactly as typed for
> a gap insertion (which has no position, and so no grid, of its own — §12.1a):
>
> ```
> nominal_slot_time(r) = requested_slot_time(r)      // no Δ term, under any timing
> ```
>
> **No portion of `Δ` — neither the pre-start seed nor any pause/resume interruption —
> is ever added to this term, regardless of when those events occurred relative to the
> appointment's creation.** This replaces any per-event timestamp comparison; there is
> no comparison, only exclusion.
>
> Every other appointment — every forward-search (route c) placement, which is every
> patient booking and the ordinary majority of staff bookings — is **unaffected**:
> `nominal_slot_time(r) = S + (rank(r)-1) x D + Δ`, exactly as §12.2a already specifies.
>
> `start(r) = max( nominal_slot_time(r), effective_finish(r-1) )` — **unchanged from
> §12.2a.** This is the sole mechanism by which delay — pre-existing or newly-occurring
> — reaches a directed/gap-inserted appointment after its creation: it is picked up only
> when the appointment immediately ahead of it in the queue is itself running, or
> projected to run, past the literal requested time.
>
> **Persistence required:** a new `visits.requested_slot_time` column (nullable),
> populated only when the creating request carried an explicit
> `requestedTime`/`targetTime` — see §20-shaped justification in the companion
> implementation document, §4: this is an input to the derivation above, not a stored
> Expected Time (§20.2 F5 is not violated) and is never read by placement, ordering, or
> capacity logic (§12.7 rule 9 is not violated).
>
> **§12.6 (never-earlier) holds for a fixed booking after its creation**: its own
> `requested_slot_time` never changes once set, and `effective_finish(r-1)` remains
> non-decreasing per §12.2a's existing proof.
>
> **`PostponementService::assertNotEarlier()` (§11a.3 rejection 1) is unchanged, and
> this is intentional** (product-owner decision, companion document §9 Q3). It continues
> to compare a postponement's newly computed Expected Time against the affected visit's
> currently-published Expected Time, and rejects outright if the new value — computed
> under this section's rule — would be earlier. This is not a gap in this section; it is
> §12.6 and §11a.3 doing their job: a patient's already-published promise is not
> weakened by this section excluding `Δ` from the *literal requested time itself*. A
> staff member postponing into a delayed session should expect this rejection whenever
> the literal time they type is earlier than the target patient's current promise, and
> must be shown that promised time to retry successfully (companion document §9 Q3
> notes a staff-web UI follow-up this raises).
>
> **Decision A (2026-09-21) — pre-Start live delay visibility, superseding this
> section's own former §9.1(a) conclusion.** While a session has not been started,
> every appointment's published Expected Time now incorporates the session's live,
> growing pre-start delay (`SessionDelayService::preStartDelayMinutes()`) — a
> deliberate reversal of the previously-pinned-at-nominal pre-start behavior. For an
> ordinary rank, `ExpectedTimeResolver::loadSessionState()` substitutes this live value
> for the flat `Δ` term pre-Start (in place of `accumulated_delay_seconds`, always 0
> before Start). For a directed/gap-inserted rank, whose own `nominal_slot_time` must
> never carry `Δ` under this section's baseline rule, the live delay reaches it only
> through a **virtual rank-0 predecessor** — `effective_finish(0) = plannedStart + live
> pre-start delay`, seeding `cascadingStartTimes()`'s existing recurrence exactly as any
> other predecessor's lateness reaches the rank after it. Post-Start, this seed is
> absent and today's frozen-`Δ` behavior is exactly unchanged. §12.6 (never-earlier)
> still holds: the seed is monotonic in `now`.
>
> **Decision B (2026-09-21) — same-gap collision/spacing, resolving this section's
> former Open Question 6.** Spec §12.7 rules 1 and 3 (no ties; minimum-`D` separation)
> have no runtime enforcement elsewhere in the code, and this section's new
> `requested_slot_time` mechanism is the first place a gap-inserted rank can actually
> collide with another (up to 3 per gap, §8.5). Resolved: a colliding gap insertion's
> own baseline is shifted later, **at creation time**, scoped to that one gap only,
> until it clears every existing sibling in the gap by at least `D` —
> `PositionClaimService::resolveGapInsertionTime()`, mirroring §12.7 rule 1's own
> stated remedy for a tie. An existing sibling is never itself touched. The §8.5
> 3-per-gap cap is unaffected — this changes only what Expected Time a gap insertion
> computes, never whether it is permitted.

---

## 11. Risks

- **RESOLVED as an operational reality, not a residual risk to this document:** the
  `assertNotEarlier()` interaction (§6, §9 Q3) will fire routinely on same-day
  postponements in a delayed session — this is the product owner's deliberate,
  accepted design, not a defect. **The residual risk is entirely UX, not domain logic:**
  without the staff-web follow-up noted in §9 Q3 (surfacing
  `error.details.published_expected_time` on this specific error, the way
  `dashboard.js` already does for `CURRENT_PATIENT_EXISTS`), staff will see this
  rejection far more often post-launch than they do today and, without a clear reason
  shown, may perceive it as a new bug rather than the intended promise-protection
  behavior it is. **Shipped: the staff-web postponement screen (`postpone.js`) now
  reads `error.details.published_expected_time` on a `409 POSTPONE_WOULD_MOVE_EARLIER`
  response**, the same pattern `dashboard.js` already used for `CURRENT_PATIENT_EXISTS`.
- **Front-of-queue delay visibility (§9 Q5) — superseded, not merely resolved, by
  Decision A.** The pre-Start half is no longer "out of scope, no mechanism needed" —
  a live pre-Start delay term now reaches every appointment's Expected Time, including a
  directed/gap-inserted rank 1, via the virtual rank-0 predecessor described in §10. This
  is a deliberate, larger behavioral reversal than originally scoped for Q5, and a real
  new test (`test_expected_time_reflects_live_pre_start_delay`) intentionally invalidates
  and replaces the pre-existing regression that asserted the opposite, pinned-at-nominal
  behavior. **Known follow-up, not yet closed:** the live-broadcast job
  (`BroadcastLiveDelayTicks::tickPreStartDelays()`) was not updated to also dispatch
  `SessionQueueRecalculated` for this newly-live pre-Start term — an SSE-connected client
  sees the corrected value only on its next fetch, not pushed live. Documented in
  `docs/LIVE_DELAY_SSE_BROADCASTING.md`'s 2026-09-21 amendment and tracked as separate,
  future work.
- **Gap-insertion tie/spacing protection (§9 Q6) — resolved via Decision B**, shipped as
  `PositionClaimService::resolveGapInsertionTime()`, applied at creation time and scoped
  to one gap. Tested: the shift itself, the (unaffected) §8.5 3-per-gap cap, and the
  Decision A + Decision B interaction in one pre-Start scenario.
- **No backfill for existing directed bookings (§9 Q4) — resolved, confirmed as intended
  scope.** Because the fix depends on a new column populated only at creation, an
  existing directed booking's Expected Time is simply unaffected by this change —
  confirmed as the accepted, forward-only scope; no backfill was implemented or is
  planned.
- The mandatory new migration (§7) is a real, if small, schema change and must go
  through the same review as any other migration in this domain (CLAUDE.md §8) —
  nullable, additive, reversible, no backfill required for existing rows.

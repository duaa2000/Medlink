# MedLink — Scheduling Algorithm Specification

**Status:** Approved rules, documentation pass. **Version:** v2 — 2026-08-22
**Approved algorithm:** Deterministic Stable Weighted Distribution with Gap-Based Online Insertion

This is the specification whose absence previously blocked all queue, distribution, and Expected-Time work under Booking Policy §20 and `CLAUDE.md` §7. Those blocks are lifted for every rule stated here as approved.

**Scope of this pass:** documentation only. No production code is written, and **no database-schema change is specified or documented here.** Where a rule needs persistence that does not exist yet, this document describes the *behavior* and marks the data-model work as deferred to a separate, separately-authorized pass. Items still genuinely undecided are marked **UNRESOLVED** and must not be implemented until approved.

---

## 1. Purpose and Scope

This document defines how MedLink turns bookings into a single ordered queue per session, how Advance and Daily bookings are distributed across a session, how Expected Time is derived and recalculated, and how patients arriving out of the normal flow are placed without disturbing anyone already in the queue.

**In scope:** queue ordering, queue-number lifecycle, Advance/Daily distribution, the Daily booking window, mid-queue insertion, late patients, cancellation and no-show behavior, Expected Time and delay propagation, emergencies and interruptions, capacity and over-capacity notification, idempotent booking creation.

**Out of scope:** everything in §19.

---

## 2. Definitions and Terminology

| Term | Meaning |
|---|---|
| **Session** | One concrete working period at a clinic on one date, with a planned start and planned end. |
| **Total Appointment Capacity** (`C`) | The session's configured total planned capacity. |
| **Advance Quota** (`Q`) | The **maximum ceiling** on Advance bookings. It is a ceiling, never a reserved block, and never a floor. |
| **Advance booking** | A booking created *before* the Daily booking window opens. |
| **Daily booking** | A booking created *after* the Daily booking window opens. |
| **Booking channel** | The `advance`/`daily` classification. Used for counting and reporting **only**; it never affects ordering. |
| **Booking origin** | Who created the booking (patient self-service vs. staff). Independent of channel. |
| **Daily Capacity** (`DC`) | See §6.1. Computed once, when the Daily window opens. |
| **Queue run** | The single, one-time event, triggered by **session start**, that assigns queue numbers for the bookings collected by that moment. The Daily booking window's state plays no part in triggering it. |
| **`queue_number`** | The stable, patient-facing integer identifying a patient's place. Never renumbered. |
| **Internal ordering key** | A separate, internal value that determines actual queue order and permits insertion between two existing entries. Never shown to patients. |
| **Expected Time** | Derived, recalculable estimate of when a patient will be seen. Never a source of truth for anything. |
| **Average consultation duration** (`D`) | The clinic-configured average length of one consultation. |
| **Operational delay** (`Δ`) | Accumulated lateness of the running session relative to its assumed schedule. |

---

## 3. Authoritative Business Invariants

These hold without exception. Any implementation that violates one is wrong regardless of how reasonable it looks.

1. **One unified queue per session.** No separate Advance and Daily queues.
2. **`booking_channel` never determines order.** It is classification and reporting only.
3. **Booking origin and booking channel are independent.** Neither may be inferred from the other.
4. **The planned session end is not a deadline.** A session runs until its appointments are done. Nothing auto-completes it, and no warning is required for passing the planned end.
5. **`queue_number` is stable once assigned.** No later booking, insertion, or override may renumber it or anyone ahead of it.
6. **Expected Time is derived, never authoritative.** It is not a source of truth for ordering, and neither is `appointment_time`.
7. **Expected Time never moves earlier.** It may stay the same or move later. Nothing pulls an appointment forward.
8. **Cancellation and no-show never advance anyone automatically.**
9. **A capacity override is explicit and authorized.** Never inferred from a client-supplied flag.
10. **The queue-number sequence may contain gaps.** A cancelled patient keeps their number.
11. **Advance bookings are spread across the session**, never given the first N consecutive positions.
12. **An insertion never disturbs anyone already placed.**
13. **At most 3 staff-directed (gap-based) insertions may sit between the same two originally-adjacent appointments.** A 4th is rejected with a clear error. *(Amended 2026-08-22 — supersedes the earlier "no cap on insertions" decision. This cap governs staff/gap-based insertion only; see §8.5.)*
14. **Booking creation is race-safe and idempotent.**

---

## 4. Booking Lifecycle

1. **Request.** A booking is requested by a patient or entered by staff, carrying an idempotency key (§17).
2. **Classification.** The server sets `booking_channel` from *when* the request arrives relative to the Daily-window opening — `advance` before it opens, `daily` after. Origin is recorded independently.
3. **Capacity evaluation.** The server checks the applicable capacity (§18). A patient-initiated booking may be refused or redirected when full. A staff manual addition is **never refused for being over capacity** — it proceeds with a warning carrying the exceed count.
4. **Persistence.** The booking is stored. **No queue number is assigned at this point** (§5).
5. **Queue run.** At **session start**, the collected bookings — every Advance booking, plus every Daily booking made before the session started — are ordered and numbered (§6, §8). The Daily booking window's state has no bearing on this event; the window may still be open at this moment and may remain open afterward (§7).
6. **Live session.** A Daily booking made *after* session start claims the next available Daily slot in the distribution pattern (§8.4). A staff-directed booking is placed at a chosen time via gap-based insertion (§8.5). Expected Times are recalculated forward only (§12).

The server is the sole authority for classification, capacity, ordering, and Expected Time. A client must never compute any of them locally.

---

## 5. Queue-Number Lifecycle

`queue_number` has three states, and moves between them exactly once each:

| State | When | Meaning |
|---|---|---|
| **Unassigned** | From creation until the queue run | The patient has a confirmed booking but no number. No provisional or placeholder number is ever stored or shown. |
| **Assigned at queue run** | At **session start** | The number becomes permanent and patient-facing. |
| **Assigned at call time** | For patients placed *after* the queue run — a post-start Daily claim (§8.4) or a staff-directed insertion (§8.5) | The patient remains unassigned and is shown by position only, receiving their number when they are called. |

**Rules.**
- A patient never sees a number that is later replaced. This is the reason unassigned is a real state rather than a placeholder.
- Once assigned, the number never changes — not by insertion, cancellation, override, status change, or internal-key rebalancing.
- Ordering is **never** derived from `queue_number`. It is derived from the internal ordering key (§8).
- **Patient-facing display while unassigned.** A final queue number is never displayed before the queue run. While `queue_number` is `NULL`, the Patient API and patient-facing documentation must show a clear non-final state — the approved copy is: *"Queue number will be assigned when the session queue starts."* No provisional or misleading final-looking number is ever shown in its place.

> The data-model change that permits an unassigned state is **deferred to a separate authorized pass** and is deliberately not specified in this document.

---

## 6. Advance and Daily Appointment Distribution

### 6.1 Daily Capacity — approved definition

```
Daily Capacity = Total Appointment Capacity
               − Advance Appointments Booked Before the Daily Booking Window Opens
```

- Evaluated **once**, at the moment the Daily window opens.
- Any Advance capacity **not used** before the window opened **becomes available to Daily bookings**. Unused Advance allocation is never held back or reserved.
- The **Advance Quota (`Q`) remains the maximum ceiling** on Advance bookings. It bounds how many Advance bookings may be taken; it plays no part in computing Daily Capacity.
- Consequently Daily Capacity is **not** `C − Q`. It is `C − A`, where `A` is what was *actually booked* in Advance by the time the window opened.

**Amendment note (2026-08-22).** This supersedes the earlier planning decision to derive the Daily maximum as `Total Capacity − Advance Quota`. That derivation is withdrawn. The definition above is consistent with Booking Policy §6's original position that Daily capacity "depends on the capacity actually remaining after active advance bookings at the time the Daily window opens" — the Policy's prose intent is retained and now given an exact formula. See §4.1 of the Booking Policy amendments.

### 6.2 The fixed weighted ratio

The Advance:Daily weighting is **fixed** and derived from configured capacity and the counts above — it is **never learned from historical clinic data**, and never recomputed from live booking counts after the queue run.

```
Advance weight : Daily weight  =  A : DC        (where DC = C − A)
```

### 6.3 The deterministic distribution function

The distribution is produced by one deterministic function. It must always return the same result for the same inputs — no randomness, and no dependence on request-execution timing.

**Required inputs, at minimum:**

| Input | Symbol |
|---|---|
| Session start time | `S` |
| Planned session end time | `E` |
| Clinic-configured average consultation duration | `D` |
| Actual number of Advance appointments | `A` |
| Allowed number of Daily appointments (Daily Capacity, §6.1) | `DC` |
| The fixed approved Advance:Daily ratio | `A : DC` (§6.2) |

**Role of `E`.** `E` is a required input to the function, but it is **informational, not a spacing driver**: it does not compress or stretch the spacing between positions. Spacing is driven by `D` alone (below). `E`'s role is to support the "may extend beyond planned end" rule — the function computes where a position falls in time using `D`, and if that falls after `E`, the position is still valid and still scheduled there (§15). `E` is not silently dropped from the function; it is carried as a parameter precisely so that behavior can be reasoned about and tested against it, even though it does not alter the spacing arithmetic.

**Spacing.** Given `S` and `D`, position `p` (1-indexed) carries a nominal time of:

```
nominal_time(p) = S + (p − 1) × D
```

The `A` Advance appointments are allocated to positions spread evenly across `1..(A + DC)` rather than to `1..A`, so their nominal times spread across the whole session rather than clustering at the start. The remaining positions carry Daily appointments — up to `DC` of them, filled as actual Daily bookings arrive (§8.4), both before and after session start.

**Special cases (approved, not left to the general function):**
- **Exactly one Advance appointment:** it is placed at the **midpoint of the session** (by planned duration, consistent with §7.2's midpoint basis); all other appointments are Daily.
- **Zero Advance appointments:** every appointment is Daily.

**Rounding rule.** When the general-case allocation produces a fractional result, round so that **Daily receives the larger share**. This is the approved tie-break direction.

> **UNRESOLVED — exact general-case accumulator.** The required inputs, the rounding direction, the role of `E`, and both special cases above are now approved. What remains open is the precise position-allocation accumulator for the general case (two or more Advance appointments) — i.e., exactly which positions in `1..(A+DC)` are Advance-eligible as a function of `k`, `A`, and `DC`. **Proposed for approval:** a deterministic accumulator (Bresenham-style) computing the `k`-th Advance position from `k`, `A`, and `DC`, with every rounding tie resolved in Daily's favour, and any residual tie broken by earliest `booked_at` then lowest id. Do not implement until this specific accumulator is approved.

### 6.4 What distribution does *not* do

Distribution influences **initial ordering and initial Expected Time only**. It never re-runs, never re-apportions after the queue run, and never moves an assigned number. This one-shot property is what makes the weighting safe against the renumbering that repeated apportionment would cause.

---

## 7. Daily-Window Timing and the Queue-Run Boundary

**These are two independent mechanisms and must not be conflated.** The Daily booking window governs when *Daily bookings may be accepted*. The queue run governs when *numbers are assigned*. Before this revision the two were the same event; **they are not.** The window may still be open when the queue run happens, and typically will be — see §7.3.

### 7.1 Opening — clinic-configured

The Daily booking window's opening time is **configured by the clinic employee**. It may be set to open **one day before the session or on the same day**. There is no fixed opening time and no mandatory one-day-before rule; the clinic chooses.

Daily booking is only available at all when the clinic has daily booking enabled.

### 7.2 Closing

The window closes at the **earliest** of:

1. **The session midpoint** — half of the session's **planned** duration has elapsed, measured from the session's **planned** start. This is an automatic close.
2. **Staff stopping intake** — an explicit employee decision.
3. **Daily Capacity reached** — as defined in §6.1.

The midpoint close is automatic and unconditional: if the window is still open when the session reaches its midpoint, it closes.

**Basis, explicitly.** The midpoint is computed from the **planned** session duration, never from a dynamically extended actual duration caused by delays. A session running late does not push the midpoint later. This is a fixed, predictable point in time known in advance.

**This midpoint governs the Daily window's closing only. It has no bearing on the queue run (§7.3), which is anchored to session start regardless of the window's state.** A session can — and typically will — reach its planned start while the Daily window is still open (since the window's own close condition is independent), and the queue run proceeds at that moment regardless.

### 7.3 The queue-run boundary — session start

**The queue run is triggered by session start.** The Daily booking window's state plays no role in determining when the queue is run.

At session start, the queue run orders and numbers every booking collected by that moment (§5, §6) — every Advance booking, and every Daily booking made before the session started, whether or not the Daily window has since closed.

The Daily window may remain open after session start, closing later per §7.2. Daily bookings made in that remaining time are **not** re-run through the queue-run process; they claim the next available Daily slot in the already-computed distribution pattern (§8.4).

### 7.4 Manual additions after the window closes

A clinic employee **may continue adding patients manually after the Daily window has closed**, and at any other time. These additions are staff-directed, gap-based insertions (§8.5, §9) — they never reopen the window and never re-run distribution.

### 7.5 Execution mode

**Scheduled execution is the primary path.** The queue run executes as a scheduled process at session start under normal operation.

**Lazy execution is a recovery fallback only** — used solely if the scheduled process did not run or failed, not as an alternative normal mechanism.

Both paths **must be idempotent**: running either path against a session that has already been queue-run is a no-op. Neither path may create duplicate queue assignments or alter an already-stable `queue_number`.

---

## 8. Stable Queue Numbers and Internal Insertion Ordering

### 8.1 Two distinct values

| | `queue_number` | Internal ordering key |
|---|---|---|
| Audience | Patient-facing | Internal only |
| Purpose | Stable identity of a place in line | Determines actual order; permits insertion |
| Mutability | Never changes once assigned | May be assigned to new entries; may be rebalanced |
| Ordering authority | **No** | **Yes** |

Order is always computed from the internal key. `queue_number` is an identifier, not a sort field.

### 8.2 Key strategy — integers with large gaps

The internal key is an **integer allocated with large gaps** between consecutive entries. An insertion between two neighbours takes an unused integer in the gap between them, leaving both neighbours untouched.

When a local gap is exhausted, a **rebalance** re-spaces internal keys in the affected region.

> **Rebalancing is strictly confined to the internal ordering key.** It must never read, write, or influence any `queue_number`. A rebalance that touched `queue_number` would violate invariant 5. This is the single most important correctness constraint in the design.

> **UNRESOLVED — gap width and rebalance trigger.** The initial gap size, and whether rebalancing runs reactively on exhaustion or as a scheduled job, are not decided.

### 8.3 Two insertion mechanisms — do not conflate

There are two distinct ways a patient can be placed after the queue run, and they work differently:

| | §8.4 Post-start Daily claim | §8.5 Staff-directed (gap-based) insertion |
|---|---|---|
| Who creates it | Patient, via a Daily booking made after session start | Clinic employee, choosing a specific time |
| Where it lands | The next available Daily slot in the pre-computed distribution pattern (§6.3) | Between whichever two neighbours the chosen time falls between |
| Position known in advance? | Yes — reserved by the pattern at the queue run | No — determined at insertion time |
| Subject to the 3-per-gap cap (§8.5)? | **No** | **Yes** |
| Capacity constraint | Daily Capacity (§6.1, §18) | None beyond the cap itself |

### 8.4 Post-start Daily claim

A Daily booking made after session start is **sequentially placed into the next available Daily position** in the pattern that the distribution function (§6.3) already computed at the queue run. It is not squeezed between two arbitrary neighbours and is not subject to the insertion cap in §8.5 — its capacity constraint is Daily Capacity itself (§6.1, §18), which independently bounds how many Daily slots exist at all.

1. The pattern's next unclaimed Daily-eligible position is identified, in ascending order.
2. That position's internal ordering key is assigned to the new booking.
3. No existing entry — Advance or Daily — is modified.
4. The booking's `queue_number` stays unassigned until it is called (§5).

This never arbitrarily reorders existing appointments, never renumbers anyone, and never replaces an already-assigned `queue_number` — it simply fills a slot the pattern always reserved for exactly this purpose.

### 8.5 Staff-directed (gap-based) insertion, and its cap

A clinic employee may insert a patient at a specific requested or selected time — a walk-in, a same-day-cancellation replacement, or an authorized over-capacity addition. This is the general gap-based mechanism, and it is the only one subject to the insertion cap:

1. The employee selects (or the patient's physical presence determines) an intended time.
2. The two neighbouring appointments whose **Expected Times** surround that intended time are identified.
3. A new internal key strictly between the two neighbours is allocated to the inserted booking.
4. **Neither neighbour's `queue_number` nor internal key is modified.** However, if the inserted appointment's duration would otherwise place it later than an existing neighbour's already-published Expected Time, that neighbour and every appointment after it are shifted **later** as necessary (§12.5, §13) — never earlier, never re-numbered, never re-keyed. Shifting Expected Time is not the same as modifying identity or order, and is required, not forbidden.
5. The inserted patient's `queue_number` stays unassigned until they are called (§5).

**Insertion cap.** At most **3** staff-directed insertions may sit between the same two originally-adjacent appointments. *(Amendment 2026-08-22 — supersedes the earlier "no cap on insertions" decision, I1. That decision is withdrawn for this mechanism.)* This cap does **not** apply to §8.4 Daily claims, which are governed by Daily Capacity instead.

**On a 4th insertion request between the same two neighbours:** the request is **rejected with a clear error** stating the gap is full. The employee must choose a different position — a different neighbour pair, or a different existing gap. The addition is not silently placed elsewhere and not force-allowed with a warning; it fails outright, distinctly from the over-capacity warning behavior in §9 and §18, which is a different situation (total capacity, not gap density) with a different rule.

---

## 9. Manual Staff Additions

A clinic employee may add a patient manually at any time, including after the Daily window has closed and after the session has passed its planned end.

- The addition is placed as a staff-directed insertion (§8.5), subject to its 3-per-gap cap.
- If the resulting total exceeds Total Appointment Capacity, the employee is shown an **over-capacity warning stating how many appointments exceed capacity** (§18).
- The addition is **never silently rejected for being over capacity.** The employee decides.
- Over-capacity status is recorded on the booking at creation time as historical fact and never revised afterwards, even if capacity configuration later changes.

---

## 10. Late-Patient Handling

A patient who arrives after their turn has passed **waits at the clinic** until staff can admit them.

- They **keep their existing `queue_number`.** No renumbering, ever.
- They are **represented as late in the queue** using the existing `deferred` status internally, which this specification defines to mean *turn passed, patient present and waiting*.
- They are **never** automatically moved to the end of the queue, never automatically given a new number, and never automatically treated as a no-show. The system does not automatically change the patient's queue position or automatically insert them into consultation — only an explicit staff action does either of those things (below).
- **No other patient is pulled forward** because someone is late.

**API visibility — internal term vs. patient-facing term.** `deferred` is an internal status name. The **Staff API exposes `deferred` directly.** The **Patient API must expose a safe, understandable representation instead** — a distinct value or message such as *"late"* — not the raw internal term. Internal terminology is not shown to patients unless the existing patient contract explicitly requires it, and it does not here.

Staff have exactly two actions for a late patient:

1. **Cancel** them (§11).
2. **"Consult this patient now"** — see below.

**"Consult this patient now" is status-only.** It moves the patient into consultation immediately. It does **not** change their `queue_number`, does **not** change their internal ordering key, and does **not** renumber or reposition anyone else. Its scheduling effect reaches later patients only through the normal delay path (§12.5).

---

## 11. Cancellation and No-Show Behavior

| Event | Effect |
|---|---|
| **Cancellation before the appointment day** | Capacity is freed and becomes bookable again within the Advance scope. |
| **Cancellation on the appointment day** | Advance capacity is **not** reopened. An operational gap is created, which staff may fill with a present patient as a staff-directed insertion (§8.5). |
| **No-show** | Recorded as such. The patient keeps their number. |

**In every case:**
- The cancelled or no-show patient **keeps their `queue_number`**; the sequence simply contains a gap. Cancellation is a status change, not a deletion.
- **Nobody is renumbered.**
- **No later appointment's Expected Time is moved earlier.** Neither a cancellation nor a no-show automatically advances anyone. An unfilled gap does not pull the queue forward.
- Only an explicit staff action ("consult this patient now", §10) brings a waiting patient in sooner, and even that changes no numbering.

---

## 12. Expected Time — Calculation and Recalculation

Expected Time is **derived** information: a recalculable estimate, never stored as truth, never used for ordering, and never authoritative for anything. §12.7 states this boundary precisely.

### 12.1 Initial calculation

Before the session runs, each appointment's initial Expected Time comes from the clinic-configured average consultation duration `D` and the approved distribution (§6.3):

```
initial_expected_time(p) = S + (p − 1) × D
```

where `S` is the session's planned start and `p` is the appointment's distributed position. Because Advance appointments are spread across `1..C` rather than packed into `1..A`, their initial Expected Times spread across the whole session — which is precisely the point: it leaves room in the middle of the session for Daily bookings and later insertions.

For Advance bookings this Expected Time is explicitly **approximate**. It is an estimate offered to the patient, not a promise of a fixed clock slot.

### 12.2 Tracking actual progress during the session

Once the session is running, the schedule is compared against reality. For each completed consultation:

```
assumed_end   = the end time the schedule assumed for that appointment
actual_end    = when the consultation actually finished
slip          = actual_end − assumed_end        (only when positive)
```

The comparison is driven by the **actual completion times of previous consultations**. This is the primary delay-detection mechanism, and it is the only mechanism needed for the ordinary case.

### 12.3 Accumulating operational delay

Operational delay `Δ` accumulates whenever a consultation finishes later than the schedule assumed:

```
Δ ← Δ + slip                (for each consultation finishing late)
Δ ← Δ + interruption_time   (for each external interruption, §14)
```

`Δ` is **monotonically non-decreasing** within a session. It is never reduced — not by a fast consultation, not by a cancellation, not by a no-show, and not by an unfilled gap. This monotonicity is what mechanically guarantees invariant 7.

A consultation that finishes *early* does not decrease `Δ` and does not pull anyone forward. At most, it means the next patient is seen at their already-published Expected Time rather than later.

### 12.4 Propagation to later appointments

For every appointment not yet seen:

```
expected_time = max( previously_published_expected_time,
                     initial_expected_time + Δ )
```

The `max(...)` is not decoration — it is the enforcement point for the never-earlier rule. Even if some input changed such that the computed value would be lower, the previously published value stands.

### 12.5 Recalculation triggers

Expected Times for later appointments are recalculated when:

1. **The queue changes** — an insertion, a manual addition, or a cancellation alters what lies ahead of a patient.
2. **A delay is detected from actual completion times** — §12.2.
3. **An emergency patient is treated outside the primary queue** — §14.
4. **An external interruption pauses consultations** — §14.

**No double-counting.** An out-of-turn consultation is **not** recalculated twice. It does not trigger its own immediate recalculation pass; its effect is absorbed through the **next normal completion** via the actual-end-time path in §12.2. There is one delay pipeline, not two.

### 12.6 The never-earlier rule

**Expected Time may remain unchanged or move later. It must never move earlier, and it must never pull an appointment forward.**

This holds for every trigger and every event without exception, including: a cancellation, a no-show, an unfilled operational gap, a run of unusually fast consultations, a patient consulted out of turn, and a session that has passed its planned end. A patient who has been told a time will never be told an earlier one.

### 12.7 Expected Time versus Ordering — Strict Boundary

*(Revised 2026-08-22. This section previously stated that two appointments may share an Expected Time. That wording is withdrawn and replaced below — see the reconciliation note at the end of this section.)*

**Four concepts are involved, and they must never be conflated:**

| Concept | Role | Authoritative for ordering? |
|---|---|---|
| **Internal ordering key** | Determines actual queue order | **Yes — the only thing that is** |
| **`queue_number`** | Stable patient-facing identity of a place | No |
| **Appointment time** | A staff-selected or requested clock time used, at the moment of insertion, only to locate the bracketing neighbours (§8.5) | No |
| **Expected Time** | Derived estimate of *when* a patient will be seen | No |

**The strict rules:**

1. **Two appointments must never have the same Expected Time.** No exception. If a computation would otherwise produce a tie — for instance, a staff-directed insertion landing at the same instant as an existing neighbour — the later one is shifted later by at least one consultation duration until no tie remains.
2. **Expected Times must be sequential according to the appointment's position in the queue.** The appointment ordered later by the internal key always has a later-or-equal-then-corrected-later Expected Time than the one before it — never the reverse.
3. **Expected Times must be separated** by at least the clinic-configured average consultation duration `D`, or by whatever the approved time-distribution logic (§6.3) computes for that position — whichever governs the appointment in question. Two consecutive Expected Times may never be closer together than this.
4. **When a delay occurs, the affected appointment and every later appointment are shifted later as required** (§12.3, §12.4) to preserve rules 1–3.
5. **Expected Time may remain unchanged or move later. It must never move earlier.** (§12.6, unchanged and reaffirmed here.)
6. **Cancellation and no-show events must not automatically pull later appointments forward.** (§11, unchanged and reaffirmed here.)
7. **Expected Time is derived scheduling information only.** It must never become the source of queue ordering, `queue_number` assignment, or internal-ordering-key assignment. Position is computed first, from the internal key; Expected Time is computed **from** position, never the reverse. Sorting by Expected Time is not permitted — it would make a derived value authoritative.
8. **A change to Expected Time must never silently change the established queue order.** Recalculating times (§12.5) never reorders, renumbers, or re-keys anyone; if a recalculation's output would imply a different order, the internal key — not Expected Time — remains the sole authority, and the discrepancy indicates a bug, not a valid state.
9. `appointment_time`, likewise, must never become a hidden source of truth for ordering.

**Reconciliation note.** The previous version of this section read: *"Two appointments may share an Expected Time; that is not a conflict and says nothing about their order."* That statement is **withdrawn** and replaced by rule 1 above. It was written to emphasize that Expected Time is not an ordering mechanism — true in intent, but "may share" was the wrong way to express it, since a real tie would leave two patients unable to tell who is seen first from the value alone. Rule 3's minimum separation is the corrected mechanism for the same underlying goal: Expected Time stays non-authoritative for ordering (rule 7) *and* stays free of ties (rule 1), simultaneously.

---

## 13. The No-Pull-Forward Invariant

Stated separately because it is the rule most easily violated by a well-intentioned optimization:

> **Nothing in MedLink ever moves an appointment earlier than the time already communicated to the patient.**

The temptation is real — an idle gap after a cancellation looks like waste, and pulling the next patient forward looks like efficiency. It is forbidden. A patient who has been told 11:20 and arrives at 11:10 must not find their turn was taken at 10:50. The only way a patient is seen earlier than published is an explicit staff decision about a patient physically present (§10), which changes no times and no numbers for anyone else.

Mechanically, this is enforced by two properties: `Δ` never decreases (§12.3), and propagation takes a `max` against the previously published value (§12.4).

---

## 14. Emergency and Clinic-Interruption Behavior

### 14.1 Emergency patient treated outside the primary queue

When a patient outside the primary queue is treated:
- The consultation consumes real time, which becomes delay for everyone behind.
- That delay reaches later appointments through the **next normal completion** (§12.2), not through an immediate second recalculation (§12.5).
- No existing `queue_number` changes. No one is renumbered or reordered.

### 14.2 External interruption that stops consultations

*(Revised 2026-08-22.)* When consultations stop for a period — an emergency outside the clinic, or any external cause — **the clinic employee explicitly determines and enters the interruption's duration.** The duration is not automatically calculated from timestamps, and no separate automatic duration-calculation rule exists or may be implemented; if the approved behavior is that staff specify it, nothing infers it instead.

- That staff-defined duration is applied as a delay to the affected appointment and to all subsequent Expected Times: `Δ ← Δ + interruption_time` (§12.3), where `interruption_time` is the value the employee entered.
- **Every completed interruption contributes exactly once to the accumulated delay applied to subsequent Expected Times.** It is added at the point the interruption is recorded as complete, and never re-applied.
- Every appointment after the interruption moves later by that duration. None moves earlier.
- **The interruption does not change queue numbers or reorder patients.** The queue's order and every assigned number are untouched. An interruption delays the session; it does not reorganize it.

**Persistence, explicitly out of scope.** Recording a staff-entered duration requires storing it somewhere. Where and how that value is persisted is data-model work **excluded from this pass** by direction — this section defines the behavior only: staff specify the duration, it applies once, and it never touches queue numbering.

---

## 15. Session Continuation After the Planned End

The session **continues until all its appointments are complete**, even after the planned end time has passed.

- The planned end is a reference, never a deadline.
- Nothing auto-completes, auto-cancels, or auto-closes a session for passing it.
- No booking is refused merely because the planned end has passed.
- **No warning is required** for exceeding the planned end. A "past planned end" indicator is informational only and blocks nothing.

The operational controls are simply: how many appointments the day allows, and how many are actually booked.

---

## 16. Booking Cutoff — Explicitly Not Implemented

A five-minute cutoff refusing bookings shortly before a session or booking boundary was **considered and deliberately dropped.**

There is **no booking cutoff window** in MedLink. Bookings are gated by the Daily-window state (§7) and by capacity (§18) — never by proximity to a boundary. This section exists so the rule is not reintroduced later on the assumption it was merely overlooked.

---

## 17. Idempotency-Key Contract

Booking creation is **idempotent**, so that a client retry — a mobile app retrying after a timeout, for instance — cannot create a duplicate booking. The full contract, approved:

| Item | Approved rule |
|---|---|
| **Header** | The client sends `Idempotency-Key` as an HTTP header. |
| **Scope** | Endpoint + clinic + authenticated actor or patient context. The same key under a different endpoint, clinic, or actor is a different key. |
| **Same key, same payload** | Return the original booking result. Do not create a duplicate booking. |
| **Same key, different payload** | Return `409 Conflict`. Do not modify the original booking. |
| **Retention** | Retained for a period sufficient to cover retries. **Initial approved value: 24 hours.** |
| **Failed request, before booking creation** | The client may retry using the same key. |
| **Successful request** | The key is stored associated with the original result, for the retention window. |

Idempotency is required in addition to, not instead of, transactional safety: booking creation must also be race-safe against concurrent requests for the same session (§14 of the invariants).

**Persistence, explicitly out of scope.** Storing keys and their associated results requires data-model work **excluded from this pass** by direction. The contract above is behavioral; where and how it is persisted is deferred.

---

## 18. Capacity and Over-Capacity Notification

### 18.1 Capacity bases

| Basis | Definition | Governs |
|---|---|---|
| Total Appointment Capacity (`C`) | Session's configured planned total | Over-capacity determination |
| Advance Quota (`Q`) | Maximum ceiling on Advance bookings | How many Advance bookings may be accepted |
| Daily Capacity (`DC`) | `C − A` (§6.1) | How many Daily bookings may be accepted |

### 18.2 Over-capacity count

Over-capacity is **total-based**:

```
over_capacity_count = total active appointments − Total Appointment Capacity
```

Reported as zero rather than negative when the session is within capacity.

**Amendment note (2026-08-22).** This supersedes the earlier Daily-based formulation (`current Daily − maximum Daily`). Over-capacity is measured against the session's total planned capacity, not against the Daily allowance.

### 18.3 Two distinct notions — do not conflate

- The **per-booking over-capacity flag** is historical fact, fixed when the booking is created and never revised, even if capacity configuration later changes.
- The **session over-capacity count** is a live computed value (§18.2).

### 18.4 Notification behavior

When a clinic employee adds a patient manually and the result exceeds capacity, the system must:
1. Inform the employee that the session is over capacity, and
2. **Display how many appointments exceed the configured capacity.**

The addition **proceeds** — it is never silently rejected for being over capacity. A patient-initiated booking, by contrast, may be refused or redirected when capacity is full; an authorized staff override is a different operation with a different rule.

---

## 19. Explicitly Out of Scope

| Item | Status |
|---|---|
| **Booking cutoff window** | Considered and dropped (§16). Not to be reintroduced. |
| **`no_show_score`** | **Reserved for future development, entirely unused.** No scoring, increment, decay, or prioritization behavior exists or may be implemented. It must not influence any rule and must not appear in any API response. |
| **Time zones beyond date interpretation** | Not modeled. The clinic timezone is respected for interpreting dates and times; no further timezone mathematics. |
| **Breaks within a session** | Not modeled. |
| **Provider unavailability windows** | Not modeled. |
| **Audit trail for queue-run and override decisions** | Not required. |
| **Historical/dynamic ratio learning** | Explicitly excluded. Ratios are fixed (§6.2). |
| **All database-schema changes** | Excluded from this pass by direction. |

---

## 20. Open Questions — UNRESOLVED

*(Revised 2026-08-22 — most prior items are now resolved; see the change log, §22.)* None of the following may be implemented until approved.

**Blocking implementation:**
1. **Exact general-case accumulator** for Advance distribution (§6.3). Required inputs, rounding direction, the role of `E`, and both special cases (exactly-one-Advance, zero-Advance) are now approved. What remains open is the precise position-allocation function for two or more Advance appointments — a proposal is recorded in §6.3 awaiting approval.
2. **Internal-key gap width and rebalance trigger** for staff-directed insertion (§8.5). Note the approved 3-per-gap cap likely simplifies this — a sufficiently wide fixed initial gap may make rebalancing unnecessary entirely — but the exact width is not decided here.

**Persistence — data-model work excluded from this pass by direction, not open policy questions:**
3. Where and how idempotency keys and their results are stored (§17).
4. Where and how a staff-entered interruption duration is recorded (§14.2).
5. The data-model change permitting `queue_number` to be `NULL` before the queue run (§5).

**Optional / future refinement:**
6. Whether a rebalance emits a queue-update notification.
7. Whether over-capacity warnings are retained for reporting despite no audit trail being required.

---

## 21. Proposed Acceptance Criteria and Test Scenarios

### 21.1 Distribution and the queue run
- Advance bookings are **not** allocated to consecutive leading positions; their positions and initial Expected Times spread across the session span.
- Fractional allocation resolves in Daily's favour.
- Daily Capacity equals `C − A` measured at window-open, not `C − Q`.
- Unused Advance allocation becomes available to Daily.
- `Q` is enforced as a ceiling on Advance bookings.
- The queue run executes once, **triggered by session start** — not by the Daily window closing, which may happen before, at, or after session start independently.
- Exactly one Advance appointment is placed at the session midpoint; zero Advance appointments means every appointment is Daily.
- The queue run is idempotent: re-running it (scheduled or lazy) against an already-run session is a no-op and alters no existing `queue_number`.
- Lazy execution occurs only when the scheduled run did not happen; it is never used as the routine path when the scheduled run succeeded.

### 21.2 Queue-number stability and insertion mechanisms
- No booking has a queue number before the queue run.
- No patient is ever shown a number that later changes.
- A post-start Daily claim (§8.4) takes the next unclaimed pattern slot and changes no existing number or key.
- A staff-directed insertion (§8.5) changes no existing number or key, though it may shift later Expected Times.
- A 4th staff-directed insertion request between the same two neighbours is rejected with a clear error; the first 3 succeed.
- A post-start Daily claim is never rejected by the 3-per-gap cap — only Daily Capacity bounds it.
- An internal-key rebalance changes no `queue_number`.
- A cancelled patient retains their number; the sequence legitimately has gaps.
- Every status transition, including `deferred` and "consult this patient now", leaves all numbers untouched.

### 21.3 Daily window
- The opening time honours the clinic's configuration, whether one day before or same day.
- The window closes at the earliest of midpoint, staff stop, and Daily Capacity reached.
- The window auto-closes at the midpoint when still open, and the midpoint is computed from the **planned** duration regardless of whether the session started late.
- The window's open/closed state has no effect on whether or when the queue run happens.
- Staff manual additions succeed after the window has closed.

### 21.4 Expected Time — the critical suite
- **Monotonicity property test:** across long randomized sequences of completions, cancellations, no-shows, insertions, out-of-turn consultations, and interruptions, **no appointment's Expected Time ever decreases.** This is the single most important test in the specification.
- A late completion propagates its slip to all later appointments.
- An early completion propagates nothing and pulls nobody forward.
- A cancellation advances nobody.
- A no-show advances nobody.
- An unfilled gap advances nobody.
- A staff-entered interruption duration adds its full value to all later appointments, exactly once per completed interruption.
- An out-of-turn consultation triggers no immediate recalculation, and its cost appears via the next normal completion — counted once, never twice.
- Sorting is never performed on Expected Time.
- **No two appointments ever share an Expected Time**, including immediately after a staff-directed insertion.
- Consecutive Expected Times are never closer together than the governing consultation duration.
- A recalculation never changes queue order, `queue_number`, or the internal ordering key — only the derived time values.

### 21.5 Late patients and out-of-turn consultation
- A late patient keeps their number, is internally represented as `deferred`, and is not auto-moved or auto-marked no-show.
- The Staff API exposes `deferred` directly; the Patient API exposes a safe representation (e.g. "late"), never the raw internal term.
- "Consult this patient now" changes status only — no number, no internal key, nobody else affected.
- The system never automatically changes a late patient's queue position or automatically inserts them into consultation — only an explicit staff action does either.

### 21.6 Capacity
- Over-capacity count is total-based and never negative in display.
- A staff manual add over capacity warns with the exceed count and still succeeds.
- The per-booking over-capacity flag survives later capacity-configuration changes unchanged.

### 21.7 Session continuation
- A session past its planned end continues accepting work and completing appointments.
- Nothing auto-completes or auto-cancels it, and no warning is emitted.

### 21.8 Idempotency and concurrency
- A replayed idempotency key returns the original booking, not a duplicate.
- Concurrent creations for one session never collide.
- Concurrent insertions between the same two neighbours never produce a duplicate or mis-ordered internal key.

---

## 22. Change Log

| Version | Date | Change |
|---|---|---|
| v1 | 2026-08-22 | Initial specification. Approves *Deterministic Stable Weighted Distribution with Gap-Based Online Insertion*. Defines Daily Capacity as `C − A` measured at window-open, superseding the earlier `C − Q` derivation. Daily-window opening is clinic-configured (one day before or same day). Expected Time calculation, delay accumulation, and the never-earlier invariant documented in full. Booking cutoff dropped. Idempotency retained. No schema changes specified. |
| v2 | 2026-08-22 | **Queue-run boundary moved from Daily-window close to session start** (§7.3) — the Daily window's state no longer determines when numbers are assigned; it independently governs only when Daily bookings are accepted (§7.1–§7.2). **Two insertion mechanisms formally separated**: post-start Daily claims against the pre-computed distribution pattern (§8.4, no cap, bounded by Daily Capacity) versus staff-directed gap-based insertion (§8.5, capped at 3 per gap, 4th request rejected — supersedes the earlier "no cap" decision I1). §12.7 rewritten: Expected Time may never tie between two appointments (withdraws the earlier "may share" wording), must be sequential and duration-separated, and a recalculation may never silently reorder the queue. §14.2 revised: interruption duration is staff-specified, not automatically calculated, and applies exactly once. §6.3 distribution function given its full required-input list (`S`, `E`, `D`, `A`, `DC`, ratio), with `E` informational rather than spacing-driving, plus the one-Advance and zero-Advance special cases. §17 Idempotency-Key contract fully specified (header, scope, same/different-payload behavior, 24-hour retention). §7.2 midpoint confirmed to use planned, not actual, session duration. §5 patient-facing copy for an unassigned queue number specified exactly. Late-patient API visibility split: Staff API exposes `deferred`, Patient API exposes a safe equivalent. Queue-run execution model set to scheduled-primary, lazy-fallback-only. Remaining UNRESOLVED narrowed to the general-case distribution accumulator and the internal-key gap width; three further items reclassified from "unresolved policy question" to "persistence excluded from this pass by direction." No schema changes specified. |

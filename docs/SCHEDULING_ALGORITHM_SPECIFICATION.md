# MedLink — Scheduling Algorithm Specification

**Status:** Approved rules through v6.5, v7.1, and v7.2, documentation pass. **No UNRESOLVED item remains (§20.4).** **Version:** v6.5 — 2026-09-16, plus **v7.1 — 2026-09-20, approved and implemented** (session-completion timing, §15), plus **v7.2 — 2026-09-21, approved and implemented** (requested-time delay isolation, §12.2b), with a **v7 redline still pending approval** (§22) for its remaining, unrelated amendments. *(v7.2 note, corrected here as a non-behavioral documentation fix: §12.2a's own "Proposed v7, pending approval" heading has lagged the actual codebase since the v7.1 entry above — `ExpectedTimeCalculator::cascadingStartTimes()` is already the sole production entry point `ExpectedTimeResolver` calls, superseding the pre-v7 `forKey()` flat model in the running system. §12.2a's cascading recurrence, and the vacated-slot-reuse and schedule-drift amendments alongside it, are treated as approved and implemented for the purposes of this v7.2 entry, which builds directly on the recurrence; the heading itself is left as a separate, tracked cleanup rather than rewritten wholesale here, to keep this pass's diff to what v7.2 actually changes.)* *(v7 note: the header previously read "v6.4" although §22's own top row was already v6.5 — corrected here as a non-behavioral fix; see the v7 change-log entry.)*
**Approved algorithm:** Deterministic Stable Weighted Distribution with Booking-Time Numbering and Gap-Based Online Insertion

This is the specification whose absence previously blocked all queue, distribution, and Expected-Time work under Booking Policy §20 and `CLAUDE.md` §7. Those blocks are lifted for every rule stated here as approved.

**Scope of this pass:** documentation only. No production code is written and no migration is created. **Unlike v1–v4, this version does specify the database changes it requires** — the "schema work excluded by direction" constraint that governed the earlier versions is lifted (§19, §20). Items still genuinely undecided are marked **UNRESOLVED** and must not be implemented until approved.

> **v5 is a breaking revision.** Two mechanisms present in v1–v4 are **removed outright**, not deprecated:
>
> 1. **The queue run no longer exists.** Queue numbers are assigned at **booking creation**, not at session start (§4, §5). Everything that described a one-time numbering event at session start is deleted.
> 2. **Session start is an explicit staff action**, never a clock event and never a scheduled process (§7.6). The scheduled-primary / lazy-fallback execution model of v2 is withdrawn.
>
> Neither mechanism was ever implemented, so this is a documentation correction rather than a migration of live behavior. Sections carrying the old rules are marked **REMOVED IN v5** rather than silently deleted, so a reader of an older copy can find what happened to them.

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
| **Planned Start** (`S`) | The session's *scheduled* start time. A plan, not an event. Reaching it does **not** mean examinations have begun. It anchors Expected Time (§12.1) and the Daily-window midpoint (§7.2). |
| **Actual Start** | The moment a clinic employee explicitly confirmed the doctor began examining patients (§7.6). Recorded as `actual_started_at`. Never inferred from the clock, never set by a scheduled process. |
| **Pre-Start Delay** | The delay accruing while the Planned Start has passed but the session has not been started, in five-minute floor steps (§12.3a). |
| **Total Appointment Capacity** (`C`) | The session's configured total planned capacity. |
| **Advance Quota** (`Q`) | The **maximum ceiling** on Advance bookings. It is a ceiling, never a reserved block, and never a floor. |
| **Advance booking** | A booking created *before* the Daily booking window opens. |
| **Daily booking** | A booking created *after* the Daily booking window opens. |
| **Booking channel** | The `advance`/`daily` classification. Used for counting and reporting **only**; it never affects ordering. Determined by creation time relative to the Daily window — never by who created the booking. |
| **Booking origin** | Who created the booking (patient self-service vs. staff). Independent of channel. |
| **Daily Capacity** (`DC`) | See §6.1. Computed once, when the Daily window opens. |
| **Placement Map** | The deterministic position→label pattern for a session, computed from `Q` and `C` (§6.3.2). A *placement* device only: it reserves no capacity for anyone and creates no bookable Daily position before the Daily window opens. |
| **`queue_number`** | The stable, patient-facing integer identifying a patient's place. Assigned at booking creation where a numbered position can be claimed (§5). Never renumbered. |
| **Internal ordering key** | A separate, internal value that determines actual queue order and permits insertion between two existing entries. Never shown to patients. Stored as `visits.sort_key`. |
| **Expected Time** | Derived, recalculable estimate of when a patient will be seen. Never a source of truth for anything. |
| **Average consultation duration** (`D`) | The clinic-configured average length of one consultation, snapshotted onto the session at materialization (§12.1). |
| **Operational delay** (`Δ`) | Accumulated lateness of the running session relative to its assumed schedule. Monotonically non-decreasing. |

**REMOVED IN v5 — "Queue run."** v1–v4 defined a *queue run*: "the single, one-time event, triggered by session start, that assigns queue numbers for the bookings collected by that moment." **This concept no longer exists.** Numbers are assigned at booking creation (§4, §5). There is no scheduled queue run, no lazy queue run, and no numbering event at session start. Any document, comment, or test still referring to a queue run is stale.

**The four values, never to be conflated.** This distinction is the backbone of the design and is restated formally in §8.1 and §12.7.

| Value | Assigned | Mutable? | Ordering authority? |
|---|---|---|---|
| **Position** | At booking creation | No | No — it is an input to the internal key |
| **`queue_number`** | At booking creation when a numbered position is claimed; otherwise at call time | **Never**, once exposed | **Never** |
| **Internal ordering key** (`sort_key`) | At booking creation, always | Only for the inserted booking itself | **Yes — the sole authority** |
| **Expected Time** | Derived on read | Recomputed; may only move later | **Never** |

---

## 3. Authoritative Business Invariants

These hold without exception. Any implementation that violates one is wrong regardless of how reasonable it looks.

1. **One unified queue per session.** No separate Advance and Daily queues.
2. **`booking_channel` never determines order.** It is classification and reporting only.
3. **Booking origin and booking channel are independent.** Neither may be inferred from the other.
4. **The planned session end is not a deadline — for running long.** A session with outstanding work runs until its appointments are done, however far past the planned end that takes, and no warning is required for passing it. *(Amended 2026-09-20 — early completion now additionally requires the planned end to have passed; see §15.)*
5. **`queue_number` is assigned at booking creation** wherever a numbered position can be claimed, and is **stable once assigned**. No later booking, insertion, cancellation, delay, or override may renumber it or anyone ahead of it. *(Amended in v5 — supersedes "assigned at the queue run.")*
6. **Expected Time is derived, never authoritative.** It is not a source of truth for ordering, and neither is `appointment_time`.
7. **Expected Time never moves earlier.** It may stay the same or move later. Nothing pulls an appointment forward.
8. **Cancellation and no-show never advance anyone automatically.**
9. **A capacity override is explicit and authorized.** Never inferred from a client-supplied flag. Available to staff only; patients have no override (§18.4).
10. **The queue-number sequence may contain gaps.** A cancelled patient keeps their number.
11. **Advance bookings are spread across the session**, never given the first N consecutive positions.
12. **An insertion never disturbs anyone already placed.**
13. **At most 3 gap insertions may sit between the same two originally-adjacent appointments.** A 4th is rejected with a clear error. *(Amended 2026-08-22 — supersedes the earlier "no cap on insertions" decision. This cap governs gap insertion only — route (a) of §8.3 — and never a slot claim onto an unclaimed position; see §8.4, §8.5.)*
14. **Booking creation is race-safe and idempotent.**
15. **Actual start is an explicit human action, never a clock event.** *(New in v5.)* Reaching the Planned Start starts nothing. Only a clinic employee's Start action begins examinations (§7.6), and it is rejected before the Planned Start.
16. **A patient may not create a Daily booking before the Daily window opens.** *(New in v5.)* Unused Daily capacity is never reserved or held on a patient's behalf, and no Daily booking opportunity is exposed before the window opens (§7.1, §7.7).
17. **Over-capacity is two distinct facts, never one.** *(New in v5.)* The per-booking flag is an immutable snapshot taken at creation; the session's over-capacity count is a live derived value that is never persisted (§18.2, §18.3).

---

## 4. Booking Lifecycle

*(Rewritten in v5. The v1–v4 lifecycle deferred numbering to a queue run at session start; that step is removed. Everything a patient needs — position, number where applicable, and Expected Time — is now established at creation.)*

The approved sequence, in order. Steps 3–8 execute inside **one transaction** holding a row lock on the session (§21.8, and the concurrency rule in §17).

```
Booking Creation
    ↓
Session Validation
    ↓
Booking Channel Determination
    ↓
Capacity Validation
    ↓
Position Allocation
    ↓
Queue Number Allocation (when applicable)
    ↓
Expected Time Calculation
    ↓
Persist Booking
    ↓
Patient can immediately see queue information
```

1. **Request.** A booking is requested by a patient or entered by staff, carrying an idempotency key (§17).
2. **Session validation.** The patient or employee selects **one specific session**. It must exist, belong to the clinic, and be open. A booking always belongs to exactly one session; the session is never inferred.
3. **Classification.** The server sets `booking_channel` from *when* the request arrives relative to the Daily-window opening — `advance` before it opens, `daily` after. Origin is recorded independently and **never** determines the channel. The full decision sequence, including what a patient may and may not do before the window opens, is §7.7.
4. **Capacity evaluation.** The server checks the applicable capacity (§18) and performs the duplicate-attendee check (§4.1). A **patient**-initiated booking that would exceed capacity is **refused** — no booking is created (§18.4). A **staff** manual addition is **never refused for being over capacity**; it proceeds after an explicit confirmation, having shown the employee the exceed count (§9, §18.4).
5. **Position allocation.** The booking claims a position, routed per §8.3 — a slot claim (§8.4) onto an unclaimed position from the placement map, or a gap insertion (§8.5, capped at 3) when the requested time genuinely falls between two already-claimed appointments. The internal ordering key is assigned here, always.
6. **Queue-number allocation.** If the claimed position is a numbered position not already held, the booking receives its `queue_number` **now** (§5). If it cannot claim one — principally a gap insertion between two already-claimed appointments — `queue_number` stays unassigned and is issued when the patient is called.
7. **Expected Time calculation.** Derived immediately from the claimed position and the session's current `Δ` (§12.1).
8. **Persistence.** The booking is stored with its position, internal key, `queue_number` where assigned, and its immutable `is_over_capacity` snapshot (§18.3).
9. **Immediately visible.** The patient can see their queue information at once. There is no waiting period, and no later event revises what they were shown.
10. **Live session.** Further bookings follow the identical path — there is no separate "before start" and "after start" mechanism. Expected Times are recalculated forward only (§12).

The server is the sole authority for classification, capacity, ordering, and Expected Time. A client must never compute any of them locally.

> **REMOVED IN v5 — step 5 of the v1–v4 lifecycle, "Queue run."** It read: *"At session start, the collected bookings — every Advance booking, plus every Daily booking made before the session started — are ordered and numbered."* That step no longer exists. Session start assigns no number and changes no number (§7.6).

### 4.1 Duplicate-attendee check

*(Added 2026-08-22.)* An account may hold more than one active booking in the same session — for example, a patient booking for themselves and separately for a family member — **provided each booking is for a different attendee.** Booking twice for the *same* attendee in the same session is rejected as a duplicate.

**Check, performed at step 3 (capacity evaluation), before persistence:**

1. Determine the intended attendee's name for the new request: the explicit `attendee_name` if supplied, otherwise the account's own registered name.
2. Compare that name, using **fuzzy normalization** (below), against the equivalent name on every other **active** booking already held by the same account (`clinic_patient_id`) in the **same session**.
3. A normalized match → **reject** the booking as a duplicate for that attendee in that session.
4. No match → **accept**; this is a different attendee, and the booking proceeds normally through classification and capacity evaluation.

**Scope, explicitly:** this check is scoped to **the same session only**. A duplicate check across other sessions, other dates, or the same doctor generally is not performed.

**Fuzzy normalization**, applied to both names before comparison: trim leading/trailing whitespace and collapse internal repeated whitespace; case-fold for any Latin characters; strip Arabic diacritics (tashkeel); unify Arabic hamza/alif variants (`أ`, `إ`, `آ` → `ا`) and unify `ة`/`ه` and `ي`/`ى` at word-final position. This is intended to catch the same name typed with ordinary spelling variation, not to perform general fuzzy/approximate string matching (no edit-distance or phonetic matching) — a name that differs by more than these normalizations is treated as a different attendee.

**Schema implication — resolved in v5.** The original unique constraint `v_sv_cp_uq` on `visits` — `unique(session_visit_id, clinic_patient_id, is_active)` — independently prevented a single `clinic_patient_id` from holding two active visits in the same session, regardless of attendee name, and so blocked this section's intended behavior at the database level. v4 recorded that as a known, named gap and deferred the fix.

**The fix is now specified.** The constraint is re-scoped to `(session_visit_id, clinic_patient_id, attendee_name_normalized, is_active)` as `v_sv_cp_an_uq`, backed by a persisted `visits.attendee_name_normalized` column carrying the normalized form defined above. Because MySQL permits multiple `NULL`s in a unique index — which would defeat the constraint entirely for self-bookings — **the application must always populate `attendee_name_normalized`**, substituting the account's own normalized registered name when `attendee_name` is `NULL`. `NULL` is never a wildcard and is never left in the column. See §20 for the migration.

*(Note added 2026-09-12, v6.2: `v_sv_cp_an_uq` is actually scoped to `is_live`, not `is_active` — a generated column added by that revision's own migration so a cancelled row stops blocking re-booking the same attendee. This note is added retroactively here for consistency with the rest of this section's cross-references.)*

> **Amendment 2026-09-20, Proposed v7 — pending approval — named side effect of widening `is_live` (§8.3, §20.1 R10).** `is_live` is shared between this constraint and the newly re-scoped `v_sv_sk_uq`. Widening its definition to also exclude `no_show` (currently it excludes only `cancelled`) means a `no_show` visit's attendee name **also** becomes available for a fresh booking by the same account in the same session — not only a cancelled visit's, as today. This is a deliberate, named consequence of R10, consistent with §11's framing that a no-show patient is not coming back, and is called out here explicitly so it is confirmed by the product owner rather than discovered later in QA.

---

## 5. Queue-Number Lifecycle

*(Rewritten in v5. v1–v4 defined three states, the middle one being "Assigned at queue run". That state is **removed**; the number is now issued at creation.)*

`queue_number` has **two** assignment moments. A booking takes exactly one of them, and having taken it, never moves again.

| State | When | Meaning |
|---|---|---|
| **Assigned at creation** | Inside the booking-creation transaction (§4 step 6) | The normal case. The booking claimed a numbered position; the number is permanent and patient-facing from that instant. |
| **Assigned at call time** | For a booking that could not claim a numbered position — principally a gap insertion (§8.5) between two already-claimed appointments | The patient holds a confirmed booking with **no number**, is correctly ordered by the internal key, and receives their number when they are called. |

**When a number is issued at creation.** A booking receives its `queue_number` at creation if, and only if, it claims a position that carries a number and that no active booking already holds. In practice this is every slot claim (§8.4, routes b and c, and every patient booking). A gap insertion (§8.5, route a) squeezes *between* two numbered positions and therefore has no number of its own to take.

**Rules.**
- A patient **never sees a number that is later replaced.** This is why "no number yet" is a real state rather than a placeholder — and it is now the *rare* case rather than the universal one.
- Once assigned, the number never changes — not by a later booking, insertion, cancellation, delay, over-capacity addition, override, or status change.
- Ordering is **never** derived from `queue_number`. It is derived from the internal ordering key (§8).
- **Nothing at session start assigns, reassigns, or inspects a queue number** (§7.6).
- **Patient-facing display while unassigned.** While `queue_number` is `NULL`, the Patient API and patient-facing surfaces must show a clear non-final state — the approved copy is: *"Queue number will be assigned when you are called."* No provisional or misleading final-looking number is ever shown in its place, and the array index in a list response must never be rendered as a number.

> **Copy change in v5.** The v2–v4 approved copy was *"Queue number will be assigned when the session queue starts."* That wording described the queue run and is now inaccurate — the queue never "starts" in that sense. The replacement above is the approved copy.

**Schema requirement.** `visits.queue_number` must be **nullable**, to represent the call-time case. See §20.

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

The Advance:Daily weighting is **fixed** and derived from configured capacity — it is **never learned from historical clinic data**, and never recomputed from live booking counts as bookings arrive.

```
Advance weight : Daily weight  =  A : DC        (where DC = C − A)
```

**Stability requirement, new in v5.** Because bookings are now numbered at creation rather than in one batch, the pattern must be **identical for the first booking of the day and the last**. A pattern computed from the *live* Advance count would change every time an Advance booking arrived, moving positions already given to patients — which invariant 5 forbids absolutely. The pattern is therefore anchored on **configuration**, not on arrivals: see §6.3.2.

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

### 6.3.1 The general-case accumulator — approved

*(Approved 2026-08-22. This section previously left the general-case accumulator UNRESOLVED; it is now settled.)*

For two or more Advance appointments, positions `1..(A+DC)` are assigned Advance or Daily eligibility by a deterministic floor-difference accumulator. *(v5: this is run once when the session is materialized, over the inputs of §6.3.2 — not "at the queue run", which no longer exists. The formula itself is unchanged.)*

```
prev ← 0
for p in 1..(A + DC):
    cur ← floor(p × A / (A + DC))
    if cur > prev:
        label(p) ← Advance
    else:
        label(p) ← Daily
    prev ← cur
```

This guarantees **exactly `A` positions labelled Advance and exactly `DC` positions labelled Daily**, for any `A`, `DC` ≥ 0 — the increments of `floor(p×A/(A+DC))` telescope from `0` to `A` over the full range, so the count of "Advance" labels is exactly `A` by construction, not merely in the typical case. It is fully deterministic: identical `A`, `DC` always produce an identical labelling, and it depends on nothing but those two integers.

**Rounding tie-break.** The `floor` operation is what implements "round so Daily receives the larger share": using `floor` (not `ceil` or round-half-up) on `p×A/(A+DC)` means a fractional boundary is resolved by keeping the current position Daily one step longer before flipping to Advance, consistent with the approved direction.

**Residual tie-break**, among two bookings of the same channel competing for the same labelled position (e.g. two Advance bookings, both eligible for the next open Advance-labelled slot): resolved by earliest `booked_at`, then lowest `id`.

**Worked and verified example.** `A = 3`, `DC = 5` (`A+DC = 8`, ratio `3:5`):

| `p` | `p×3` | `p×3/8` | `floor` | label |
|---|---|---|---|---|
| 1 | 3 | 0.375 | 0 | Daily |
| 2 | 6 | 0.75 | 0 | Daily |
| 3 | 9 | 1.125 | 1 | **Advance** |
| 4 | 12 | 1.5 | 1 | Daily |
| 5 | 15 | 1.875 | 1 | Daily |
| 6 | 18 | 2.25 | 2 | **Advance** |
| 7 | 21 | 2.625 | 2 | Daily |
| 8 | 24 | 3.0 | 3 | **Advance** |

Result: Advance lands on positions `{3, 6, 8}` — exactly `A = 3` positions, spread across the full range as required by invariant 11, not clustered at the start. This table was computed and checked programmatically; it is a certified reference vector, not merely illustrative.

### 6.3.2 The Placement Map — approved

*(New in v5. This section exists because numbering moved to booking creation and the pattern must therefore be stable before any booking exists.)*

**The problem.** `§6.3` takes the *actual* Advance count `A` as an input. Under the v1–v4 queue run that was fine: `A` was known and final at the single moment the function ran. Under booking-time numbering it is not. If Advance booking #1 arrives and the pattern is computed with `A = 1`, the approved special case places it at the session midpoint. When Advance booking #2 arrives and the pattern is recomputed with `A = 2`, the labelling changes — and **the first patient's position moves.** That is renumbering, and invariant 5 forbids it without exception.

**The approved resolution.** The map is anchored on **configuration**, which is fixed for the life of the session, rather than on arrivals, which are not:

```
placement_map = distribute(Q, C − Q)

    where C = the session's Total Appointment Capacity  (max_patients)
          Q = the session's Advance Quota               (advance_booking_quota)
```

Both values are snapshotted onto the session when it is materialized from its schedule template, so the map is a **pure function of two stored integers** and is byte-identical every time it is computed. It need not be stored: `distribute` is deterministic and side-effect-free (§6.3.1), and which positions are *claimed* is recoverable from the internal keys already on the bookings.

**The map reserves no capacity. This is the critical point, and it is easy to get wrong.**

The map answers exactly one question — *which positions may an Advance booking take, so that Advance spreads across the session instead of clustering at the start* (invariant 11). It answers no question about capacity, and it does not create a bookable Daily position. Specifically:

- **Nothing is withheld from Advance.** Advance is already bounded by `Q` (§18.1). Labelling `Q` positions Advance-eligible removes no opportunity Advance would otherwise have had.
- **Nothing is reserved for Daily patients.** The Daily-labelled positions are simply *unclaimed*. No patient may create a Daily booking before the window opens under any circumstances (§7.7, invariant 16), so no opportunity is being held on anyone's behalf and none may be advertised.
- **Unused Advance allocation still flows to Daily.** Once the window is open, a Daily booking may claim **any** unclaimed position, including an Advance-labelled one nobody filled (§8.3, "Available slot"). That reproduces `Daily Capacity = C − A` (§6.1) exactly, with no release step and no state to track.
- **Capacity accounting is untouched.** Whether a booking is permitted remains governed solely by §18 and §6.1. The map governs *where* a permitted booking sits, never *whether* it is permitted.

> **Explicitly rejected.** An earlier draft of this revision proposed hard-reserving the Advance block until the Daily window opened, then "releasing" the remainder. **That design is withdrawn and must not be implemented.** It would have let a Daily booking be refused while Advance seats sat empty, contradicting §6.1, and it required a `daily_window_released_at` column that this specification does not define and does not want.

**Stability requirement.** The map is stable only while `C` and `Q` are stable. Therefore: **once a session holds any active booking, `max_patients` and `advance_booking_quota` are immutable for that session except under the 2026-09-24 template-edit amendment below.** A direct edit to the session could still violate this and must be refused.

**Amendment 2026-09-24 — future generated sessions follow their template, with today excluded.** This explicitly supersedes the former blanket statement that "a template edit never reaches an already-generated day," and only for the narrow case described here. Editing a clinic's weekly schedule template updates already-materialized sessions that match the same clinic, weekday, and template slot identity, but only when the session date is strictly later than "today" in the clinic's timezone. The propagated snapshot fields are exactly the fields materialized from template/clinic state at session creation: `start_time`, `end_time`, `max_patients`, `advance_booking_quota`, and `consultation_duration_minutes`. Past sessions are never touched. Today's session is also never touched, even if it has not started, has no bookings, or would otherwise appear safe to recalculate.

For touched future sessions, the cascade is automatic and part of saving the template edit. Existing appointments whose place still fits in the updated session window have their derived Expected Time recalculated through the existing Expected Time machinery. Existing appointments whose original slot no longer exists in that updated window, including appointments past the new end or beyond the new capacity pattern, are moved through the existing postponement mechanism: the old appointment is cancelled in place, keeps its identity slot, and a new appointment receives a new `queue_number`. `visits.is_over_capacity` remains immutable and is never recomputed for an existing Visit as part of this cascade.

**Amendment 2026-09-25 — `requested_slot_time` shifts by the cascade's own `start_time` delta.** A directed-slot-claim or gap-inserted visit (§12.2b) in a session this cascade touches has its stored `requested_slot_time` shifted by exactly `new_start_time − old_start_time` (the same delta already applied to the session's own snapshot fields), in the same update pass and under the same row lock — preserving the staff/patient's original intent (e.g. "the session's first slot") rather than leaving it pinned to the old literal clock time, and rather than demoting the visit to ordinary forward-search placement. This is a **narrow, single-trigger exception** to §12.2b's "its own `requested_slot_time` never changes once set" — it fires only for this specific cascade (a strictly-future, in-scope template-edit propagation, §6.3.2 above), and nowhere else: a later booking, insertion, cancellation, delay, or any other event outside this one cascade must never touch an existing visit's `requested_slot_time`, exactly as §12.2b already requires. After the shift, Expected Time is not separately recomputed by this amendment — it falls out of the existing `ExpectedTimeResolver`/`ExpectedTimeCalculator` machinery (§12.2a/§12.2b) unchanged, the same way it already does for any other stored `requested_slot_time`. A shifted visit is subject to the same "still fits in the updated window" test as any other appointment in this cascade: if the shifted time would fall at or beyond the new `end_time`, the visit is postponed through the existing mechanism (previous paragraph) instead of persisting an out-of-window `requested_slot_time`. A shifted visit's Expected Time change also goes through the same strictly-future-only earlier-movement check this cascade already applies to every other recalculated appointment (§12.6's sole cascade exception, previous paragraph) — this amendment grants no separate allowance to move a shifted visit's Expected Time earlier.

### 6.4 What distribution does *not* do

Distribution influences **initial ordering and initial Expected Time only**. It never re-apportions, and never moves a position that has already been claimed or a number that has already been assigned. *(v5: this is now stronger than in v1–v4. Because the map is a pure function of two immutable integers (§6.3.2), it cannot drift at all — the "one-shot" property is guaranteed by construction rather than by running the function only once.)*

---

## 7. Daily-Window Timing and Session Start

*(Retitled and substantially rewritten in v5. The former title was "Daily-Window Timing and the Queue-Run Boundary".)*

**These are two independent mechanisms and must not be conflated.** The Daily booking window governs when *Daily bookings may be accepted*. Session start governs when *examinations actually begin*. Neither governs when numbers are assigned — nothing does any more, because numbers are assigned at booking creation (§5).

A session can reach its Planned Start with the Daily window still open, can be started late while the window has already closed, or can have the window close before the doctor ever arrives. All three are normal. No rule in this specification makes one depend on the other.

### 7.1 Opening — clinic-configured

The Daily booking window's opening time is **configured by the clinic employee**. It may be set to open **one day before the session or on the same day**. There is no fixed opening time and no mandatory one-day-before rule; the clinic chooses.

Daily booking is only available at all when the clinic has daily booking enabled.

#### Two shapes for that choice *(amended 2026-09-16)*

The clinic states the opening in one of two equivalent shapes, and uses exactly one at a time:

| Shape | Stored as | Reads |
|---|---|---|
| A fixed clock time | `clinics.daily_booking_opens_at` + `daily_booking_opens_days_before` (`0` that morning, `1` the evening before) | "The window opens at 08:00, every working day" |
| An offset from the session | `clinics.daily_booking_opens_minutes_before` | "The window opens 90 minutes before the session starts" |

They are not interchangeable. The offset is relative to *that* session's planned start, so a single stored value lands at a different clock time on every day whose session starts at a different hour — a clinic opening at 09:00 on Sunday and 10:00 on Monday cannot express "always 08:00" with one offset. The clock time exists for exactly that statement.

**Precedence.** When `daily_booking_opens_at` is set it is the authority and the offset is inert; when it is `null` the offset governs, which is how every clinic behaved before the clock time existed. When neither is set an enabled window has **no opening moment** and is treated as not yet open — the conservative reading, which refuses a patient Daily capacity the clinic never opened rather than handing it over.

Whichever shape governs, it is the single boundary that §2 uses to classify a booking as `advance` or `daily`, and the one published to patients as `daily_booking_opening_time`.

This amendment changes no other rule: it widens how the §7.1 choice is *expressed*, not what the window does once open, and §7.2's closing triggers are untouched.

### 7.2 Closing

The window closes at the **earliest** of:

1. **The session midpoint** — half of the session's **planned** duration has elapsed, measured from the session's **planned** start. This is an automatic close.
2. **Staff stopping intake** — an explicit employee decision.
3. **Daily Capacity reached** — as defined in §6.1.

The midpoint close is automatic and unconditional: if the window is still open when the session reaches its midpoint, it closes.

**Basis, explicitly.** The midpoint is computed from the **planned** session duration, never from a dynamically extended actual duration caused by delays. A session running late does not push the midpoint later. This is a fixed, predictable point in time known in advance.

**This midpoint governs the Daily window's closing only.** It has no bearing on session start (§7.6) and no bearing on numbering (§5).

**A late doctor does not extend the window.** If the Planned Start passes and the session has not been started, the midpoint still arrives on schedule and the window still closes — potentially before a single patient has been seen. This is deliberate: the closing time must be a fixed, predictable point known in advance, and staff may in any case continue adding patients manually after it closes (§7.4, §9). Re-anchoring the midpoint to the Actual Start was considered during the v5 revision and **rejected**, because it would make the window's closing time unknowable until the doctor arrived.

### 7.3 REMOVED IN v5 — the queue-run boundary

*(This section previously read: "The queue run is triggered by session start… At session start, the queue run orders and numbers every booking collected by that moment.")*

**There is no queue-run boundary, because there is no queue run.** Queue numbers are assigned at booking creation (§4, §5). Session start assigns nothing, renumbers nothing, and inspects no `queue_number` (§7.6).

The section number is retained as a tombstone so that a reader holding a v2–v4 copy, or a code comment citing "§7.3", can see what became of it.

### 7.4 Manual additions after the window closes

A clinic employee **may continue adding patients manually after the Daily window has closed**, and at any other time. These additions route per §8.3 — a slot claim when one is available, gap insertion only when the requested time genuinely falls between two claimed appointments (§9) — and never reopen the window or re-run distribution.

### 7.5 REMOVED IN v5 — execution mode

*(This section previously read: "Scheduled execution is the primary path. The queue run executes as a scheduled process at session start under normal operation. Lazy execution is a recovery fallback only…")*

**Both paths are withdrawn.** There is no scheduled process and no lazy fallback, because there is nothing left for either to execute. Numbering happens synchronously inside the booking-creation transaction (§4), and session start is an explicit human action that no scheduler may perform (§7.6).

**No scheduled process may start a session, assign a number, or advance any appointment's status.** A scheduler that could start a session would defeat the entire purpose of §7.6 — it would tell patients examinations had begun when no doctor had arrived.

### 7.6 Session start — the explicit staff action

*(New in v5.)*

**Reaching the Planned Start starts nothing.** The Planned Start is a plan; the doctor's arrival is a fact, and only a person can attest to it. A session becomes operationally started when, and only when, a clinic employee invokes the **Start Today's Appointment Session** action.

**Preconditions.** The action is accepted only when all hold:

1. The employee is authorized for the session's clinic.
2. The session's status is `open` — a `completed` or `cancelled` session cannot be started.
3. **`now >= Planned Start`.** A request before the Planned Start is **rejected** with a clear validation error naming the planned time. The session is not started, no examination begins, and nothing about the queue changes.

**Effects, and only these.** On success the session records `actual_started_at`, and the accumulated Pre-Start Delay is frozen into `Δ` (§12.3a).

**What it does *not* do.** It assigns no `queue_number`. It changes no `queue_number`. It reorders nobody, re-keys nobody, and re-runs no distribution. Its only effect on Expected Time is via the frozen delay.

**No actor is recorded.** `actual_started_at` records *when*, never *who*. Consistent with §19, no audit trail is required for this action, and no `started_by_staff_id` field exists in the data model, the request, or any API response. This is a deliberate decision, not an omission.

**Idempotency — a property of the transition itself.** Starting a session is an **idempotent state transition**, independently of the `Idempotency-Key` mechanism in §17:

- A Start request against an **already-started** session returns **success with the session's existing state** — including when no `Idempotency-Key` was supplied at all. It is not an error and not a conflict.
- **`actual_started_at` is never rewritten** by a repeat request. The first successful Start fixes it permanently.
- Consequently a secretary double-clicking the button, or a client retrying over a flaky connection, is always safe.
- Where an `Idempotency-Key` *is* supplied, §17 applies additionally — the two mechanisms compose and neither replaces the other.

**Concurrency.** Two simultaneous Start requests must result in exactly one write of `actual_started_at`. The transition executes under a row lock on the session, and the loser observes the winner's value and returns it (§21.10).

**Before the session is started.** Patients must be told plainly that the doctor has not begun examinations, and must **never** be shown a state implying examinations are underway merely because the clock passed the Planned Start. Bookings continue to be accepted normally throughout, subject to §7.7 and §18 — a late doctor blocks no booking.

### 7.7 Patient session selection and channel determination

*(New in v5. This makes explicit a decision sequence that v1–v4 left implicit, and pins down what a patient may do before the Daily window opens.)*

A patient selects **one specific eligible session**. The channel follows from that selection together with the creation time. **It is never inferred from the session's date alone**, and never from who is creating the booking.

Given a selected session `S` and the current moment `T`:

| Case | Outcome |
|---|---|
| `S.date` is in the **future** | `channel = advance`. Requires remaining Advance capacity (bounded by `Q` and by `C`, §18.1). If none remains, the booking is refused. |
| `S.date` is **today**, clinic has **daily booking disabled** | The whole capacity is Advance (Booking Policy §6). Treated exactly as the future case. |
| `S.date` is **today**, Daily window **not yet open** | The patient **may not create a Daily booking, under any circumstances** (invariant 16). If Advance capacity remains, the booking is `advance`. If it does not, the request is **refused**, and the response should state when the Daily window opens. |
| `S.date` is **today**, Daily window **open** | `channel = daily`, provided the session is otherwise eligible and Daily Capacity remains (§6.1). |
| `S.date` is **today**, Daily window **closed** (§7.2) | No patient-facing route remains for today. Staff may still add manually (§7.4, §9). |
| `S.date` is in the **past** | Not bookable. |

**Staff are governed by the same channel rule but not by the same gate.** A staff-created booking is **not automatically Daily** — its channel is determined by creation time exactly as above (invariant 3). But staff are not blocked by the "window not yet open" or "window closed" rows: an employee may add a patient manually at any time (§7.4, §9). A staff booking made before the Daily window opens is classified `advance`.

**No Daily opportunity may be exposed early.** Before the window opens, availability responses must not advertise Daily capacity, must not present Daily capacity as bookable, and must not imply that a Daily position is being held for the patient. Unused Daily capacity is not reserved on anyone's behalf.

---

## 8. Stable Queue Numbers and Internal Insertion Ordering

### 8.1 Two distinct values

| | `queue_number` | Internal ordering key |
|---|---|---|
| Audience | Patient-facing | Internal only |
| Purpose | Stable identity of a place in line | Determines actual order; permits insertion |
| Mutability | Never changes once assigned | May be assigned to new entries; never rebalanced (§8.2 — no rebalance mechanism exists) |
| Ordering authority | **No** | **Yes** |

Order is always computed from the internal key. `queue_number` is an identifier, not a sort field.

### 8.2 Key strategy — integers with a fixed gap of 1000

*(Approved 2026-08-22 — supersedes the earlier UNRESOLVED gap-width item.)*

The internal key is an **integer**, derived from the claimed position in steps of **1000**: position 1 gets key `1000`, position 2 gets key `2000`, position 3 gets key `3000`, and so on. This spacing is fixed, not configurable per session. *(v5: the key is assigned when the booking claims its position at creation (§4 step 5), not "at the queue run". The arithmetic is unchanged.)*

An insertion between two neighbours takes an unused integer strictly between their keys, leaving both neighbours untouched. With a gap of 1000 and the approved 3-per-gap cap (§8.5), the widest possible subdivision a gap ever sees is 4 pieces (the original gap split by 3 insertions) — comfortably within a 1000-wide integer gap. **No rebalancing mechanism exists or is needed.** The fixed gap width and the 3-per-gap cap together are sufficient by construction: the cap guarantees no gap is ever asked to hold more than 3 insertions, and 1000 is far wider than 3 insertions could ever exhaust.

**Rebalancing is deliberately not part of this design.** It must never read, write, or influence any `queue_number` in any case — this remains the governing correctness constraint even though no rebalance mechanism exists, since a future change to the cap or the gap width must preserve it.

### 8.3 Three placement routes — do not conflate

*(Revised 2026-08-22. Retitled in v5: these routes previously applied only "after the queue run"; they now apply to **every booking**, since every booking claims its position at creation. The routes themselves, the routing order, and the cap are unchanged.)*

| | (a) Gap insertion | (b) Slot claim, staff-directed | (c) Slot claim, no time given |
|---|---|---|---|
| Who creates it | Clinic employee, time falls **between two already-claimed appointments** | Clinic employee, time falls **on an unclaimed slot** | Clinic employee, **no time specified** — or **any patient booking** |
| Where it lands | Between the two neighbours the chosen time falls between | The specific unclaimed slot the chosen time maps to | The first unclaimed slot at-or-after the current moment |
| Position known in advance? | No — determined at insertion time | Yes — it is a specific reserved slot | Yes — the pattern reserved it; which one is picked at claim time |
| Subject to the 3-per-gap cap (§8.5)? | **Yes** | **No** | **No** |
| Capacity constraint | The cap itself | Daily Capacity (§6.1, §18) for a Daily-labelled slot | Daily Capacity (§6.1, §18) for a Daily-labelled slot |

**"Available slot," defined.** A slot is available if it is a position in the placement map (§6.3.2) — whether labelled Advance or Daily — that no active booking has yet claimed. This includes an Advance-labelled position nobody filled with an Advance booking: consistent with §6.1, unused Advance allocation flows to Daily use, so a Daily claim may take an unfilled Advance-labelled slot exactly as it would take a Daily-labelled one.

> **Amendment 2026-09-20, Proposed v7 — pending approval. "Available" widened to include a vacated slot, for route (c) only.** Previously a position occupied by a `cancelled`, `no_show`, or same-day-postponed-away visit was **not** available — its internal key stayed "historically attached to that cancelled record" (§11) and only a fresh gap insertion (§8.5) or an unrelated unclaimed slot elsewhere could fill the operational gap it left. This is withdrawn **for route (c) only** — a no-time-specified booking, whether patient self-service or a staff addition with no time given. For route (c)'s forward search alone, a position also counts as available when:
>
> - it is an unclaimed placement-map position (unchanged), **or**
> - it is a placement-map position within the **current session** whose only occupying visit is now `cancelled`, `no_show`, or was the source row of a same-day postponement (cancelled in place per §11a.1) — i.e. its occupying visit's `sort_key` is still set but the visit is no longer live.
>
> The forward, earliest-first search (route c, above) treats both kinds of candidate positions identically, in chronological order — there is no priority order between "never claimed" and "vacated"; whichever is earliest wins.
>
> **Route (a) gap insertion and route (b) staff-directed-time claims are unaffected.** A gap insertion still never reuses a vacated key (§11 is otherwise unchanged), and a staff-directed time that names a specific vacated slot is still handled as today (a gap insertion or a slot-claim per the existing routing decision) — this amendment only widens what route (c)'s *forward search* is permitted to consider.
>
> **The new booking claims the identical `sort_key`.** This is possible because `v_sv_sk_uq` (the unique index guarding `sort_key`) is re-scoped from `(session_visit_id, sort_key, is_active)` to `(session_visit_id, sort_key, is_live)` — see §20.1 R10 and §20.3 G5. The vacated visit's own row is left **completely untouched**: its own `sort_key`, `queue_number`, and status stay exactly as they are. "History is not reclaimed" continues to mean exactly what §11 already says — only the *position*, not the historical row, becomes claimable again.
>
> **Numbering — corrected during implementation.** The new booking does **not** take `queue_number = position`, even though it is an ordinary slot claim in every other respect. The vacated visit's own `queue_number` — equal to that same position number — remains permanently reserved (`v_sv_qn_uq`, still scoped to `is_active`, §20.3 G5), so the position's "natural" number is already taken and cannot be issued a second time. The new booking instead receives a **genuinely fresh number**, computed the same way §8.3.1's append-past-the-map already computes one: one past the highest canonical position ever claimed in the session (live or vacated), or one past the map's own size, whichever is larger. Its internal key and Expected Time are still the reused position's own (§12.1/§12.1a) — only the patient-facing number differs from the position number, which is new for this one case and stated here explicitly so it is not mistaken for the ordinary rule.
>
> **Expected Time** is computed the normal way for the position it claims (§12.1/§12.1a, or its v7 §12.2a successor). Nothing about §8.4 or §12 changes for this booking beyond widening which positions its forward search may consider and the numbering correction above.
>
> **This does not relax capacity or channel gating.** §7.7 and §18 are evaluated exactly as for any other route (c) booking — a Daily booking still may not claim a vacated Advance-labelled or Daily-labelled slot before the Daily window opens (invariant 16), and capacity is still checked under the session lock. This amendment only widens *where* the forward search is allowed to look; it never changes *whether* the resulting booking is permitted.
>
> **Worked example.** A 5-position session, all claimed: `#1 #2 #3 #4 #5`. Appointment `#3` is cancelled. A new patient books with no time specified. Under the pre-v7 rule, the forward search would find no unclaimed in-map position and (for staff) append past position 5, or (for a patient) be refused if the map is otherwise exhausted. Under this amendment, position 3 — the earliest vacated-or-unclaimed position — is available, and the new booking claims it directly: it receives a fresh `queue_number`, its Expected Time is position 3's ordinary Expected Time (subject to §12), and appointment `#3`'s own cancelled row, `sort_key`, and (now-superseded) `queue_number` are untouched.

**Availability is not permission.** A position being unclaimed says only that it is *free*; it never says the requester may take it. Whether this booking may be created at all is decided earlier, at §4 step 3 (channel, §7.7) and step 4 (capacity, §18). In particular, a Daily-labelled position sitting unclaimed before the Daily window opens is **not** bookable by a patient and must not be presented as such (invariant 16).

**Routing decision, evaluated in this order:**
1. Does the requested time fall strictly between two appointments that already hold internal keys? → **Route (a)**, §8.5.
2. Is there no requested time, or does the requested time map to an unclaimed slot? → **Route (b) or (c)**, §8.4.
3. Does none of the above yield a position, and is the requester **staff**? → **Append beyond the map**, §8.3.1. A patient is refused instead.

### 8.3.1 Append beyond the map — the staff overflow path

*(Approved 2026-08-26, v6.1. Previously unstated: v6 and earlier described the three routes above and stopped, leaving two ordinary staff situations with no route at all.)*

The placement map holds exactly `C` positions at fixed nominal times (§6.3.2). Two everyday situations exhaust it while §9 still requires the booking to be accepted:

- **Every position is claimed** — the over-capacity addition of §18.4, which is warned-then-confirmed, never refused.
- **Every remaining position has already elapsed** — a walk-in arriving late in the day. §8.4's forward-only search correctly skips those positions, because taking one would publish an Expected Time in the past, but that leaves nothing to take.

In both, §9 guarantees the employee may add the patient and the map has nowhere to put them. **The booking is appended after the last position:**

| | Rule |
|---|---|
| **Who** | **Staff only.** A patient booking that exhausts the map is refused (§18.4), and no client flag unlocks this path. Patients have no "at any time" guarantee to honour |
| **Where** | Position `max(C, highest claimed position) + 1` — after everyone already placed, never between two of them |
| **Internal key** | The canonical key for that position, `position × 1000` (§8.2). A real key, not a synthetic or negative one |
| **`queue_number`** | **Assigned immediately**, like any slot claim (§5). This is *not* the unnumbered case of §8.5 — an appended booking sits after every numbered position rather than between two of them, so the next integer is exactly right |
| **Cap** | None. The 3-per-gap cap governs gap insertion (§8.5) and does not apply here, exactly as it does not apply to §8.4 |
| **Effect on others** | None. No existing `queue_number`, internal key, or Expected Time is modified. Appending adds a position at the end; it moves nobody |

This is what a late or over-capacity walk-in physically **is** — seen after everyone already scheduled — and it is consistent with §15, where a session simply runs past its planned end rather than closing. Note that appending never violates §13: the appended patient takes a new last position, so no existing appointment moves at all, let alone earlier.

**Amendment 2026-09-16, v6.4.** The *position* computed here (`max(C, highest claimed) + 1`) carries no reference to "now" — nothing in this section ever claimed it did. Because §12.1a gives a beyond-map key no slot basis at all (only rank), a small or already-heavily-populated map can append a walk-in at a rank whose Expected Time has already elapsed, even though the position arithmetic above is entirely correct. This is not a contradiction with the "no Expected Time in the past" reasoning above — that reasoning is about §8.4's forward search skipping elapsed *positions*, which appending never revisits. The Expected Time actually published for an appended key is therefore **floored at the current moment on every read** (`ExpectedTimeResolver`, not stored — §20.2 F5 stands), exactly like the §8.5 amendment below and for the identical reason: `now` only advances, so this cannot violate §12.6.

**Capacity is unaffected as a decision.** Appending is a *placement* answer, not a capacity one. Whether an over-capacity booking may exist at all is settled earlier by §18.4's warn-then-confirm, and the resulting Visit is stamped `is_over_capacity` per §18.3 exactly as it would be anywhere else. Availability is not permission (§8.3) cuts both ways: the map running out is not, by itself, a refusal for staff.

### 8.4 Slot claim (routes b and c — the normal path for every booking)

*(Retitled in v5. Formerly "routes b, c, and the patient post-start Daily claim". A patient's booking is no longer a special post-start case: **every** patient booking is a route (c) slot claim, whether made weeks ahead or mid-session.)*

This is the shared mechanism behind every ordinary booking: any patient booking, a staff-directed booking at a time that lands on an unclaimed slot (route b), and a staff-directed booking with no time specified (route c). All claim an unclaimed position from the placement map (§6.3.2) — none squeezes between two arbitrary neighbours, and **none is subject to the 3-per-gap cap in §8.5**.

1. **Which slot:**
   - Patient booking, or staff route (c) — no time given: the **first unclaimed slot at-or-after the current moment** carrying a label the booking's channel may take, searching forward only. An unclaimed slot whose nominal time has already passed is skipped — no patient is ever given an Expected Time in the past.
   - Staff route (b) — a time was given: the specific unclaimed slot that time maps to. **Corollary, amended 2026-09-16 (v6.4), further amended below (v7, pending approval):** if that specific slot's nominal time has already passed by the time the request is made, the request is **refused outright** (`REQUESTED_TIME_IN_PAST`) rather than silently substituted with route (c)'s forward search, as this corollary read before v6.4. The caller named a specific clock time; confirming a different one without their knowledge is exactly what §11a.4 already forbids for postponement, and there is no principled reason booking should differ. A caller who wants "whenever" already has that option — omit the time and let route (c) run.
>
> **Amendment 2026-09-20, Proposed v7 — pending approval — schedule drift is not the same situation as a genuinely elapsed time, and gets a different answer.** The v6.4 rule above conflates two distinct cases under one hard refusal, and — confirmed against the current implementation during this drafting pass — the code does not even consistently apply it: `PositionClaimService::claimAtRequestedTime()` only refuses when the **literal requested clock value itself** is already before `now`; when the requested time is still `>= now` but the position it *maps to* (via §8.4's bucketing) carries a canonical nominal time already in the past — which happens whenever accumulated schedule drift has moved the real, adjusted slot later than the literal clock value the caller typed — the code today silently falls through to route (c)'s forward search instead of refusing, handing the caller a different position than the one they asked for without telling them. This is exactly the outcome the v6.4 text says must never happen, and it is a live bug in the current implementation, not merely a gap this amendment introduces. See §8.4a below for the corrected rule, which resolves both the specification gap and this implementation defect in one mechanism.
2. That slot's internal ordering key is assigned to the new booking.
3. No existing entry — Advance or Daily — is modified.
4. **The booking receives its `queue_number` immediately** (§5), since a slot claim by definition takes a numbered position that nobody holds. *(Changed in v5: v1–v4 left a slot claim unassigned until call time, because numbering was batched at the queue run. It no longer is.)*

This never arbitrarily reorders existing appointments, never renumbers anyone, and never replaces an already-assigned `queue_number` — it simply fills a position the map always allowed for exactly this purpose. Its capacity constraint is the applicable capacity in §18 and §6.1 — never the insertion cap, which does not apply here.

### 8.4a Schedule-drift proposal — Proposed v7, pending approval

*(New in v7 — proposed. Resolves the case the v6.4 amendment to §8.4/§8.5 conflated, and the implementation defect noted there.)*

**Two situations, distinguished precisely — not by "is the typed time before now":**

| Case | Test | Outcome |
|---|---|---|
| **1 — Schedule drift.** The named position exists; accumulated delay has simply moved its real, adjusted start later than the literal clock value the caller typed. | The requested time is **`>= now`**, but the position it maps to (§8.4's bucketing, or the neighbour pair for a gap insertion, §8.5) has an **effective** (delay-adjusted — §12, including any approved cascading model) start time that is already `< now`, or is already claimed such that honouring the literal time would require an unrequested gap insertion. | **Propose, then require explicit confirmation** — see below. Never created on the strength of the first request. |
| **2 — Genuinely in the past.** The caller named a time that has already elapsed relative to real wall-clock time, independent of any drift. | The **literal requested clock time itself** is `< now`. | **Hard refusal, unchanged from v6.4** — `REQUESTED_TIME_IN_PAST` for a manual booking, `POSTPONE_TIME_IN_PAST` for a same-day postponement. Not proposed, not silently substituted. |

The boundary is deliberately **not** "was the typed time before now" — a schedule-drift case (case 1) can itself involve a typed time that, taken literally, already looks late by the time the server responds; what distinguishes it from case 2 is that a real, not-yet-passed position exists nearby that the system can name as an alternative, rather than nothing being nameable at all.

**Case 1 mechanism — propose, then explicit confirm, mirroring §18.4 and §11a.4's existing shape:**

1. The server computes the nearest actually-available adjusted position or slot to the one the caller named, applying whatever delay model is currently approved (§12).
2. The server returns this as a `proposed_alternative` (the adjusted clock time and the position/route it would use) and creates **nothing**.
3. The booking or postponement is created only on a **second, explicit-confirmation request** naming that proposed alternative. An unconfirmed first request changes nothing, exactly as §18.4's over-capacity warning and §11a.4's postponement confirmation already work.
4. On confirmation, the position is **recomputed under the session lock** at confirmation time, not trusted from the first request's view — identical in spirit to §18.4's "recomputed under lock" rule. If drift has moved further in the interim, the server may need to propose again rather than silently honour a now-stale alternative.

**This governs both §8.4 route (b) and §8.5 gap insertion identically** — a staff-directed booking time and a same-day postponement's `target_time`/`shift_minutes`-derived time (routed through the identical mechanism per §8.5's existing note) receive the same case-1/case-2 treatment.

**No new data-model concept.** No per-visit consultation-duration override is introduced by this section — `consultation_duration_minutes` remains the single session-level snapshot of §12.1/§20.1 R8. §8.5 step 4's existing automatic later-shifting of neighbours when an inserted appointment would otherwise land past a published Expected Time is **unaffected and requires no change** — it already honours an exact staff-typed time between two claimed neighbours by shifting the later one, which is a different mechanism from the drift-proposal above and needs no spec amendment, only regression-test coverage (§21.2).

### 8.5 Gap insertion (route a), and its cap

A clinic employee inserting a patient at a time that falls **between two appointments that already hold internal keys** — a walk-in with no free slot nearby, a same-day-cancellation replacement squeezed at a busy point, or an authorized over-capacity addition at a specific moment — uses gap insertion:

1. The employee selects an intended time that falls between two already-claimed neighbours.
2. The two neighbouring appointments whose **Expected Times** surround that intended time are identified.
3. A new internal key strictly between the two neighbours is allocated to the inserted booking.
4. **Neither neighbour's `queue_number` nor internal key is modified.** However, if the inserted appointment's duration would otherwise place it later than an existing neighbour's already-published Expected Time, that neighbour and every appointment after it are shifted **later** as necessary (§12.5, §13) — never earlier, never re-numbered, never re-keyed. Shifting Expected Time is not the same as modifying identity or order, and is required, not forbidden.
5. The inserted patient's `queue_number` **stays unassigned until they are called** (§5). This is the one remaining case where a booking has no number at creation, and it is unavoidable: a gap insertion sits *between* two numbered positions and so has no number of its own to take. Assigning it the next unused integer would misrepresent its position; renumbering its neighbours to make room is forbidden by invariant 5.

   **Worked example.** A queue holds `#1 · #2 · #3 · #4 · #5`. An employee inserts a patient at a time falling between `#4` and `#5`. The new booking takes an internal key strictly between theirs — it is correctly seen fifth, before `#5` — but `#4` and `#5` keep their numbers unchanged, and the inserted patient is shown the approved "assigned when you are called" copy rather than any number.

**Insertion cap.** At most **3** gap insertions may sit between the same two originally-adjacent appointments. *(Amendment 2026-08-22 — supersedes the earlier "no cap on insertions" decision, I1. That decision is withdrawn for this mechanism.)* This cap does **not** apply to §8.4 slot claims (routes b, c, or the patient post-start Daily claim), which are governed by Daily Capacity instead.

**On a 4th gap-insertion request between the same two neighbours:** the request is **rejected with a clear error** stating the gap is full. The employee must choose a different position — a different neighbour pair, or an available slot elsewhere (route b/c). The addition is not silently placed elsewhere and not force-allowed with a warning; it fails outright, distinctly from the over-capacity warning behavior in §9 and §18, which is a different situation (total capacity, not gap density) with a different rule.

**Amendment 2026-09-16, v6.4 — an intended time that has already elapsed is refused, not silently inserted.** This section never previously compared the two neighbours' Expected Times to the current moment: an employee naming a time that fell between two already-elapsed neighbours (routine, once a session is well underway) still produced a gap insertion, whose Expected Time — derived from rank alone, per §12.1a, since a gap insertion owns no slot — could itself already be in the past. The rule is now the same one §8.4's route (b) corollary states above: an explicit intended time already elapsed by the time the request is made is **refused outright** (`REQUESTED_TIME_IN_PAST` for a manual booking, `POSTPONE_TIME_IN_PAST` for a same-day postponement's `target_time` or `shift_minutes`-derived time — `PostponementService` routes through this identical mechanism), never silently redirected or silently squeezed in regardless. The employee must name a time that has not yet elapsed, or omit the time and let §8.4's forward search decide.

> **Amendment 2026-09-20, Proposed v7 — pending approval.** As with §8.4's route (b) corollary, this refusal is now split into the two cases §8.4a defines: a literal requested time already before `now` (case 2) is still refused outright exactly as above; an intended time that is not itself in the past but whose bracketing neighbours have drifted later than it (case 1, schedule drift) instead receives §8.4a's propose-then-confirm treatment, applying to a gap insertion's neighbour pair exactly as it applies to §8.4's slot.

---

## 9. Manual Staff Additions

A clinic employee may add a patient manually at any time, including after the Daily window has closed and after the session has passed its planned end.

- The addition routes per §8.3: an unclaimed slot is used whenever one is available (no time given, or a given time that maps to a free slot) — only a time genuinely falling between two already-claimed appointments becomes a gap insertion subject to the 3-per-gap cap (§8.5).
- **A staff booking is not automatically Daily.** Its `booking_channel` is determined by creation time exactly as a patient's would be (§7.7, invariant 3). An employee adding a patient before the Daily window opens creates an `advance` booking.
- **Staff are not subject to the patient-facing Daily gate.** An employee may add a patient before the Daily window opens and after it has closed. Invariant 16 constrains patient self-service only.
- If the resulting total exceeds Total Appointment Capacity, the employee is shown an **over-capacity warning stating how many appointments exceed capacity** (§18.4), and the booking is created only on the employee's **explicit confirmation**.
- The addition is **never silently rejected for being over capacity**, and never silently accepted either. The employee decides, knowingly.
- Over-capacity status is recorded on the booking at creation time as historical fact and never revised afterwards, even if capacity configuration later changes (§18.3).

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
| **Cancellation on the appointment day** | Advance capacity is **not** reopened. An operational gap is created, which staff may fill with a present patient per §8.3 routing. **The cancelled visit's own internal key is not reclaimed** — it remains historically attached to that cancelled record (§10 of the invariants). The vacated *position* is not an "available slot" for gap insertion (§8.5) or staff-directed-time claims (§8.4 route b) — filling the gap by one of those routes still proceeds on the replacement's own merits, exactly as before. **Proposed v7 — pending approval:** for route (c) alone (no time specified), the vacated position *is* now an available slot per §8.3's amended definition, and a forward-searching booking may claim it directly, at the identical `sort_key` — see §8.3. |
| **No-show** | Recorded as such. The patient keeps their number. **Proposed v7 — pending approval:** a no-show's position is likewise treated as available for route (c) only, per §8.3's amended definition — same mechanism as a same-day cancellation, above. |

**In every case:**
- The cancelled or no-show patient **keeps their `queue_number`**; the sequence simply contains a gap. Cancellation is a status change, not a deletion.
- **Nobody is renumbered.**
- **No later appointment's Expected Time is moved earlier.** Neither a cancellation nor a no-show automatically advances anyone. An unfilled gap does not pull the queue forward.
- Only an explicit staff action ("consult this patient now", §10) brings a waiting patient in sooner, and even that changes no numbering.

---

## 11a. Postponement — approved

*(New in v6. This replaces the UNRESOLVED postponement entry carried by §20 in v1–v5. Nothing here is a new mechanism: postponement reuses the placement routes of §8.3 and the numbering rules of §5 unchanged.)*

Postponement moves an appointment **later** — never earlier. It is available for the **same day** or for a **different day**.

### 11a.1 Single-patient postponement

The patient's appointment is **cancelled in place** — keeping its internal ordering key, so the position it vacates stays occupied and nobody behind it advances (§13) — and a **new appointment** is created at the requested new position. Which mechanism places it is decided by exactly the same routing as any other placement (§8.3):

| The requested new position… | Route | Cap |
|---|---|---|
| falls **strictly between two already-claimed appointments** | **Gap insertion** (§8.5) | **Yes — the 3-per-gap cap applies.** A 4th between the same two neighbours is rejected |
| maps to an **unclaimed slot** in the placement map (§6.3.2) | **Slot claim** (§8.4) | No |

**Nobody else is touched.** No existing patient is renumbered, no existing `queue_number` changes, and no existing internal key is rewritten. The number sequence may legitimately contain gaps afterwards (invariant 10).

**What happens to the postponed patient's own `queue_number`:**

*(Amended 2026-09-12. v6 kept the number for a same-day postponement; that is withdrawn, for the reason set out below.)*

| Postponement | `queue_number` |
|---|---|
| **Same day** — the patient stays in the same session | **A new number**, assigned by the session's normal rules for the position they move to (§5) |
| **Different day** — the patient moves to another session | **A new number**, assigned by the target session's normal rules, exactly as if this were a new booking there (§5). Their number in the original session is not carried across |

One rule, both cases: **a postponed patient always receives a new number.**

**Why the same-day exception was withdrawn.** It could not be honoured. A postponement leaves the patient's old position occupied — that is what stops everyone behind them being pulled earlier (§11a.4, §12.4) — so the vacated row survives, and it must keep its own `queue_number` because a cancelled appointment keeps its number precisely so nobody reuses it (§11). Two live rows cannot hold one number. Keeping the old rule would have required either giving the vacated row no number, which breaks §11's reservation, or leaving the patient's position unmoved, which is not a postponement at all.

**Invariant 5 is not weakened by this.** The invariant forbids a number being replaced *silently* — a patient must never be shown a number that the system later changes underneath them. A postponement is an explicit, staff-confirmed action affecting exactly one patient (§11a.4), and the different-day case has always issued a new number, so the patient-facing behaviour is now consistent rather than conditional on a distinction they cannot see. **No other patient's number changes, ever.**

### 11a.2 Group postponement

A group of appointments may be selected **by time range** — for example, every appointment from 12:00 onward. The group may be postponed in one of two ways:

**(a) Shifted later within the same session.** A single specified duration is applied as an offset to every appointment in the group. Relative order within the group is preserved. Per §11a.1, this is still a postponement of each appointment in the group: every one of them is cancelled in place and re-created at its shifted position, so every one of them receives a new `queue_number` — no other patient's number changes.

**(b) Postponed to a different day.** The appointments are **cancelled in the original session** and **re-scheduled as new bookings in the target session**. As new bookings they are subject to that session's normal capacity, channel, and placement rules (§7.7, §8, §18) — a target session that cannot take them refuses them like any other booking.

### 11a.3 Rejection cases — hard errors

Each of these must fail with a clear error. None may be silently adjusted, partially applied, or forced through.

1. **Moving anyone earlier.** A postponement — single or group — to a time **earlier than any already-published Expected Time** of the affected appointments is rejected. This is §12.6 and §13 applied at the point of request rather than discovered afterwards.
2. **Source session not active.** Postponing from a session that is `completed` or `cancelled` is rejected.
3. **Patient already finished.** Postponing an appointment whose status is `completed` or `no_show` is rejected.

### 11a.4 Constraints that continue to apply

- **Expected Time may stay the same or move later; it must never move earlier for any affected patient** (§12.6). This covers patients *not* being postponed as much as those who are: a group shifted later leaves a gap, and that gap pulls nobody forward (§13).
- **The internal ordering key remains the sole authority for queue order** (§12.7). Postponement changes the key; it never sorts by `queue_number` or by Expected Time, and it never lets a recalculated time imply a different order.
- **Explicit staff confirmation is required before the change is applied**, in the same shape as the over-capacity confirmation flow of §18.4: the employee is shown what will change and confirms it. A postponement is never applied on the strength of a single unconfirmed request.
- **No actor is recorded and no audit trail is kept**, consistent with §19.

### 11a.5 Endpoint implications — documentation level only

Noted so the contract is anticipated, not specified in detail here. See `STAFF_API_DOCS.md` §7.7.

- Postponement is a **staff-only** operation. Patients cannot postpone; the patient-facing action remains cancellation.
- The request must distinguish **single versus group**, carry the **target** (a new time within the session, or a target session for a different day), and carry the **explicit confirmation flag**.
- The response must report the resulting position and Expected Time for each affected appointment, and — for the different-day case — the new `queue_number` assigned in the target session.
- Rejections in §11a.3 are business-rule failures, not validation typos, and warrant distinguishable error codes.
- The different-day path **creates bookings**, so the idempotency contract of §17 already governs that half of it by definition.

---

## 12. Expected Time — Calculation and Recalculation

Expected Time is **derived** information: a recalculable estimate, never stored as truth, never used for ordering, and never authoritative for anything. §12.7 states this boundary precisely.

### 12.1 Initial calculation

Each appointment's initial Expected Time comes from the average consultation duration `D` and the appointment's position in the placement map (§6.3.2):

```
initial_expected_time(p) = S + (p − 1) × D
```

where `S` is the session's **Planned Start** — never its Actual Start — and `p` is the appointment's claimed position. Because Advance appointments are spread across `1..C` rather than packed into `1..A`, their initial Expected Times spread across the whole session — which is precisely the point: it leaves room in the middle of the session for Daily bookings and later insertions.

**Computed at booking creation** (§4 step 7), not at any later batch event, and returned to the patient in the booking response.

For Advance bookings this Expected Time is explicitly **approximate**. It is an estimate offered to the patient, not a promise of a fixed clock slot.

**`D` is snapshotted onto the session.** *(New in v5.)* `D` is captured when the session is materialized and is used unchanged for that session's lifetime. A mid-session edit to the clinic's configured duration must not apply retroactively. This is not a convenience: `D` is the one input to `initial_expected_time` that could otherwise *shrink*, and a shrinking `D` would compute earlier times for appointments already published — violating §12.6. Freezing `D` closes that hole at the source. See §12.4 for why this makes a stored "published time" column unnecessary.

### 12.1a Position and rank — the published time is the later of the two

*(New 2026-09-13. This states a reconciliation the specification always required but never wrote down; §12.1 and §12.5 each assumed a different basis.)*

`initial_expected_time(p)` above is anchored on the **claimed position**. §12.5 requires something the position cannot express: an insertion ahead of a patient must push that patient **later**, and a gap insertion (§8.5) holds a key *between* two positions and so has no position of its own. That needs the appointment's **rank** among the session's ordered keys.

Neither basis is right alone:

| | The slot, `S + (p − 1) × D` | The rank |
|---|---|---|
| A booking that claimed a position further ahead than the queue has filled | **Correct** — the patient was given that clock time | Wrong — understates it, sometimes by hours |
| A gap insertion | No answer — it owns no position | **Correct** |
| An appointment with someone inserted ahead of it | Wrong — unmoved | **Correct** — pushed later |
| A booking appended past the end of the map (§8.3.1) | Wrong — the map's arithmetic has no meaning beyond its own range | **Correct** — "seen after everyone already scheduled" |

**The published time is therefore the later of the two:**

```
expected_time = max( slot_time(p), rank_time(r) ) + Δ
```

where `p` is the position the key owns — a key that is not a multiple of the step owns none, and neither does a position past `C` — and `r` is the key's rank among the session's ordered keys, cancelled and no-show appointments included (§13).

**§12.6 still holds structurally.** Both terms are non-decreasing for a fixed booking: a position never moves at all, a rank never decreases because nobody is re-keyed and cancellations leave their slot occupied, `D` is frozen (§12.1) and `Δ` never shrinks (§12.3). The maximum of two non-decreasing terms cannot decrease. No stored published time is required, and §20.2 F5 stands.

**§12.2 measures slip against this same value.** That is not an implementation detail: measuring a consultation's overrun against a time the patient was never shown converts an idle gap into recorded delay. A patient holding the 12:00 slot in a lightly-booked session, seen at 12:00 and finished at 12:15, must slip **zero** — under the rank basis alone it recorded two hours, and `Δ` never decreases.

### 12.2 Tracking actual progress during the session

Once the session is running, the schedule is compared against reality. For each completed consultation:

```
assumed_end   = the end time the schedule assumed for that appointment
actual_end    = when the consultation actually finished
slip          = actual_end − assumed_end        (only when positive)
```

The comparison is driven by the **actual completion times of previous consultations**. This is the primary delay-detection mechanism, and it is the only mechanism needed for the ordinary case.

> **Proposed v7 — pending approval. §12.2–§12.4 superseded by a per-appointment cascading model.** The flat-`Δ` mechanism these three sections describe (§12.2's slip measurement feeding one session-wide scalar, applied uniformly to every remaining appointment) is replaced by the recurrence in the new §12.2a below. §12.2's own definitions of `assumed_end`/`actual_end`/`slip` are **retained** — they remain the vocabulary the recurrence uses — but the outcome of a slip is no longer "add to the one shared `Δ`"; it is "this specific appointment's own effective finish time, which the next rank's `start()` takes a `max()` against." Read §12.2a immediately after this section; §12.3 and §12.4 as originally written describe the superseded model and are retained below only so a reader holding a pre-v7 copy can see what changed and why (per this document's own convention of tombstoning removed mechanisms rather than deleting them silently, e.g. §7.3, §7.5).

### 12.2a The cascading recurrence — Proposed v7, pending approval

*(New in v7 — proposed. Replaces the flat-`Δ` propagation of §12.3–§12.4 with a recurrence local to each appointment's rank, so that only the actual chain of affected appointments shifts, by exactly the overrun amount, and a later appointment with enough natural slack absorbs the delay and stops the cascade — without any special-cased "does this one need to move" branch.)*

For appointment at rank `r` (1-indexed, the existing rank basis of §12.1a):

```
finish(r) = start(r) + D
start(r)  = max( nominal_slot_time(r),      // §12.1 — the position's own promised clock time; absent (no term) for a keyless rank — §12.1a
                  effective_finish(r − 1) )  // the cascading term, new in v7
```

**Corrected during implementation: no explicit "previously published" term is needed, and none is added.** An earlier draft of this section carried a third term, `previously_published_expected_time(r)`, to state the never-earlier rule (§12.6) explicitly inside the formula. It is withdrawn as redundant, for exactly the reason §12.4 already gives for the pre-v7 flat model: every term below is structurally non-decreasing for a fixed booking — `nominal_slot_time(r)` cannot decrease (a position never moves, `D` and the flat pause/resume/pre-start delay are frozen or monotonic), and `effective_finish(r − 1)` cannot decrease either (`ended_at` is fixed once written, the live `now` term only grows, and `finish(r − 1)` cannot decrease by the same argument one rank earlier). A `max()` of non-decreasing terms is itself non-decreasing, by induction over every rank in turn — so no stored "last shown" value is needed, consistent with §20.2 F5.

`effective_finish(r − 1)`, evaluated in priority order:

1. **`visits.ended_at`** for appointment `r − 1`, if it has actually completed. This is real, authoritative data already stored per-visit — no new column is required.
2. **The live value, if appointment `r − 1` is the current `in_progress` visit** (the "at most one current patient" invariant, `docs/OPERATIONAL_MODEL_EXAMINE_NOW.md` §3) **and `now` already exceeds its own `finish(r − 1)`:** the term is `now`, reported to the exact minute, with no flooring. *(Confirmable default, not a silent decision: §12.3a's 5-minute floor is a pre-start-specific, patient-facing rounding choice, not a general rule for every delay signal — this recurrence defaults to exact-minute reporting for a live in-progress overrun. If the product owner wants the same 5-minute floor applied here for UI consistency, that is a one-line change to this rule, but it should be a deliberate choice, not inherited by assumption.)* This term is derived on read, nothing is written, and it is monotonically non-decreasing because it is driven only by the passage of real time — structurally identical in spirit to §12.3a's pre-start mechanism, applied to a running consultation instead of an unstarted session.
3. **Otherwise, `finish(r − 1)` computed recursively** by this same formula — appointment `r − 1` has not started yet, so its own finish is itself a projection.

**Why this satisfies the request exactly.** Because `start(r)` takes a `max()` against `nominal_slot_time(r)`, an appointment with a wide natural gap ahead of it (an unclaimed intervening position, or simply generous natural spacing) absorbs lateness automatically and silently stops the cascade — this falls out of the recurrence, not from an explicit branch. A large enough delay still reaches past several naturally-slack positions exactly as far as the arithmetic carries it, without any special-cased "how far does this reach" logic.

**Composition with §12.1a — refined during implementation.** §12.1a's `slot_time(p)` term is retained verbatim as this recurrence's `nominal_slot_time(r)` term. Its `rank_time(r)` term, however, is **not** reproduced by a distinct formula or by treating case 3 above as special — it is reproduced by applying `finish(r) = start(r) + D` **uniformly to every rank, whether or not anyone is actually running late**. A rank with no `nominal_slot_time` of its own (a gap insertion or an appended key, §12.1a's "no slot basis" case) has `start(r)` equal to pure `effective_finish(r − 1)`, and it still consumes one full `D` passing through the chain to the next rank — purely arithmetically, with nobody late at all — exactly as §12.1a's old `rank_time` term did. Running this one recurrence for every rank already produces §12.1a's reconciliation as the special case where nothing is late; §12.1a's own formula is superseded by this section rather than kept as a second, parallel mechanism.

**Worked example — the approved reference case.** `D = 15` minutes.

| Event | Result |
|---|---|
| A consultation nominally `10:00–10:15` actually finishes at `10:25` (10 minutes of slip). | `effective_finish` for that rank is `10:25`. |
| Next claimed appointment's own nominal slot is `10:15`. | Cascades to `10:25`: `max(10:15, 10:25) = 10:25`. |
| *Alternatively*, the next claimed appointment's own nominal slot was already `10:30` (an unclaimed position sat between them). | **Does not move**: `max(10:30, 10:25) = 10:30`, and nothing after it moves either — the cascade is fully absorbed here. |
| The shifted `10:25` appointment then finishes on time at `10:40`, and the following claimed appointment's nominal slot is `11:00`. | **Does not move**: `max(11:00, 10:40) = 11:00` — the cascade was already fully absorbed at the previous step. |

**Emergency and interruption — reconciled explicitly, not defaulted silently:**

- **§14.1 (emergency outside the primary queue).** The emergency's consumed time is modeled as extending `effective_finish` of whichever rank `k` immediately precedes the next normal rank — i.e., an anonymous, zero-rank interstitial episode inserted between rank `k` and `k+1` that simply pushes rank `k`'s `effective_finish` later by the emergency's duration. This composes correctly because `effective_finish` is already "whatever real time the room actually became free," independent of who occupied it — no separate rule is needed for "occupied by an emergency" versus "occupied by the queue's own next patient."
- **§14.2 (pause/resume interruption) — kept as a flat, global term, not folded into per-rank cascading.** Justification, stated explicitly rather than defaulted: an interruption is clinic-wide dead time, not a property of any single appointment's own slip, so attributing it to one rank's `effective_finish` would misrepresent its cause. It is instead added uniformly to every rank's `nominal_slot_time` term: `nominal_slot_time(r) → nominal_slot_time(r) + Δ_pause`, where `Δ_pause` is the sum of completed interruption durations (`resumed_at − paused_at`, §14.2, unchanged) for the session so far. This preserves §14.2's existing semantics exactly (every appointment after an interruption moves later by its full duration, none moves earlier) while every other source of delay becomes per-rank. This is why `session_visits.accumulated_delay_seconds` is **not** fully retired — see §20.1 R11.
- **§12.3a (pre-start delay) — the base case for rank 1.** `effective_finish(0) = max(actual_started_at, the live pre-start-delay-derived value while the session remains unstarted)`. The existing freeze-at-Start behavior (freeze at the last floor-5 value shown; residual absorbed as ordinary slip, §12.3a) composes directly as the seed of this recursion with no special-casing — confirmed by re-reading `SessionDelayService`'s existing pure methods, none of which need to change.

**Compliance with what must remain true, verified:**
- **§12.6, never-earlier** — preserved structurally: `max()` against `previously_published_expected_time(r)` is retained as a term, unchanged in role and unchanged in effect.
- **§12.7 rule 1/3, no ties and minimum-`D` separation** — the `+D` step in `finish(r) = start(r) + D` preserves this for consecutive ranks by construction. For a gap-inserted key (rank-only, §12.1a's "no slot basis" case) and for a §8.3.1 append-past-the-map key (also rank-only), the same recurrence applies with the slot term simply absent — identical reasoning to today, unaffected by this change.
- **§12.7 rule 7/8, ordering authority** — this recurrence produces only a **derived time** from the existing rank/`sort_key` ordering; it never writes `sort_key`, never reorders, and must never be read as implying a re-ordering. Stated here as an explicit non-goal.
- **§18.3 (`is_over_capacity`, write-once) and §17 (idempotency/row-lock contract)** — untouched. This change is purely to Expected-Time derivation and does not touch capacity, ordering, or booking-creation locking.

### 12.2b Requested-time baseline for directed and gap-inserted appointments — v7.2, approved 2026-09-21

*(New. Addresses a gap in §12.2a: the flat `Δ`-contributing components — the §12.3a pre-start seed and §14.2 resolved pause/resume durations — are, as specified there, added uniformly to `nominal_slot_time(r)` for every rank, including one created by an explicit staff-directed request after some of that `Δ` had already accrued. A staff member typing a literal clock time has no reason to expect it inflated by delay that predates their request. Companion document: `docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md`.)*

**For any appointment placed via an explicit requested clock time** — a directed slot claim (§8.4, route b) or a gap insertion (§8.5, route a), whether from a new booking or a same-day postponement — **its own `nominal_slot_time(r)` is the literal requested clock time itself**, snapped to the claimed position's own grid time for a directed slot claim (unchanged from today's placement arithmetic), or used exactly as typed for a gap insertion (which has no position, and so no grid, of its own — §12.1a):

```
nominal_slot_time(r) = requested_slot_time(r)      // no Δ term, under any timing
```

**No portion of `Δ` — neither the pre-start seed nor any pause/resume interruption — is ever added to this term, regardless of when those events occurred relative to the appointment's creation.** There is no per-event timestamp comparison; there is only exclusion.

Every other appointment — every forward-search (route c) placement, which is every patient booking and the ordinary majority of staff bookings — is **unaffected**: `nominal_slot_time(r) = S + (rank(r)-1) x D + Δ`, exactly as §12.2a already specifies.

`start(r) = max( nominal_slot_time(r), effective_finish(r-1) )` — **unchanged from §12.2a.** This is the sole mechanism by which delay — pre-existing or newly-occurring — reaches a directed/gap-inserted appointment after its creation: it is picked up only when the appointment immediately ahead of it in the queue is itself running, or projected to run, past the literal requested time.

**Persistence required:** a new `visits.requested_slot_time` column (nullable datetime), populated only when the creating request carried an explicit `requestedTime`/`targetTime` (§20.1). This is an *input* to the derivation above, not a stored Expected Time — §20.2 F5 is not violated, the same way `plannedStart` and `D` are stored inputs to the same formula — and it is never read by placement, ordering, or capacity logic (§12.7 rule 9 is not violated).

**§12.6 (never-earlier) holds for a fixed booking after its creation**: its own `requested_slot_time` never changes once set — **except for the one narrow trigger added by the 2026-09-25 amendment at §6.3.2**, a strictly-future template-edit cascade shifting it by the session's own `start_time` delta — and `effective_finish(r-1)` remains non-decreasing per §12.2a's existing proof.

**`PostponementService::assertNotEarlier()` (§11a.3 rejection 1) is unchanged, and this is intentional.** It continues to compare a postponement's newly computed Expected Time against the affected visit's currently-published Expected Time, and rejects outright if the new value — computed under this section's rule — would be earlier. This is not a gap; it is §12.6 and §11a.3 doing their job: a patient's already-published promise is not weakened by this section excluding `Δ` from the *literal requested time itself*. A staff member postponing into a delayed session should expect this rejection whenever the literal time they type is earlier than the target patient's current promise, and must be shown that promised time to retry successfully — the exception payload already carries `published_expected_time` (`PostponeWouldMoveEarlierException::forVisit()`), and the staff-web postponement screen (`postpone.js`) now reads it explicitly on a `409 POSTPONE_WOULD_MOVE_EARLIER` response, the same way `dashboard.js` already does for `CURRENT_PATIENT_EXISTS`.

**Decision A (2026-09-21) — pre-Start live delay visibility, superseding the companion document's former conclusion that this was out of scope.** While a session has **not** been started (`actual_started_at IS NULL`), every appointment's published Expected Time must incorporate the session's **live**, growing pre-start delay (`SessionDelayService::preStartDelayMinutes()`, the same 5-minute-floored value §12.3a defines and that freezes into `accumulated_delay_seconds` at Start) — moment by moment, not pinned at nominal as it was before this amendment. This is a deliberate reversal of previously-tested, previously-approved behavior (the pre-v7.2 reading of §21.10, and the reproduction test this amendment updates).

- For an ordinary forward-search (route c) rank, pre-Start: `ExpectedTimeResolver::loadSessionState()` substitutes `preStartDelayMinutes(plannedStart, now) x 60` for the flat `Δ` term feeding `forRank()`/`cascadingStartTimes()`, in place of `accumulated_delay_seconds` (which is always 0 pre-Start — nothing writes it until Start freezes it). Post-Start, the existing frozen `accumulated_delay_seconds` behavior is exactly unchanged.
- For a directed/gap-inserted rank, its own `nominal_slot_time` (the literal requested time, no Δ) must **not** change — Decision A reaches it only through the cascade, via a **virtual rank-0 predecessor**: `effective_finish(0) = plannedStart + preStartDelayMinutes(plannedStart, now) x 60`, re-evaluated live on every read, seeding `cascadingStartTimes()`'s `previousEffectiveFinish` before rank 1 (which today starts `null`, giving rank 1 no predecessor at all). This mechanism was chosen after re-verifying the actual shape of `cascadingStartTimes()`: rank 1 already takes `max(nominal(1), previousEffectiveFinish)`, so seeding that one value reaches every rank downstream through the existing recurrence with no other change to the formula. Post-Start (or when the caller passes no seed), this term is `null` and reproduces today's behavior exactly — rank 1 has no predecessor.
- §12.6 (never-earlier) still holds: the live pre-start term is monotonic in `now` (a floored, growing elapsed interval), so a later read cannot publish an earlier Expected Time than an earlier read did, for an ordinary rank or a directed/gap-inserted one alike.

**Decision B (2026-09-21) — same-gap collision/spacing for gap-inserted literal times, resolving the companion document's Open Question 6.** Spec §12.7 rules 1 ("no ties") and 3 ("at least `D` apart") have no runtime enforcement anywhere in the code, and §12.2b's new `requested_slot_time` mechanism is the first place a gap-inserted rank can actually collide with, or land within less than `D` of, another appointment's Expected Time — up to 3 insertions are permitted in the same gap (§8.5), and nothing previously stopped two of them from being given identical or near-identical literal times.

- **Scoped to the same gap only** — the up-to-3 insertions between the same two originally-adjacent canonical positions (§8.5). A session-wide check was considered and rejected: it would make one gap's insertion depend on an unrelated appointment elsewhere in the session, which the existing `max()` cascade and staff judgment already handle adequately outside this narrow surface. No realistic session-wide collision risk was found that this narrower scope leaves uncovered.
- **Applied at creation time**, to the value that becomes `requested_slot_time` — never computed live on every read. `PositionClaimService::resolveGapInsertionTime()` (pure; takes the new request's literal time, the sibling times already stored for that gap, and `D`) shifts the new appointment's own baseline later, iteratively, until it clears every existing sibling in the gap by at least `D` — mirroring §12.7 rule 1's own stated remedy for a tie. An existing sibling's own time is never touched. This keeps the *derivation* (§20.2 F5) fully live and re-run on every read — only this one clock-time *input*, like the literal time itself, is a fixed, settled fact once a booking exists; computing the shift live on every read instead would mean an already-published Expected Time could move as *later* siblings are added to the same gap, which nothing else in this specification permits.
- **The §8.5 3-per-gap cap is unaffected** — Decision B changes only what Expected Time a gap insertion computes, never whether the insertion itself is permitted; the cap is enforced entirely upstream, in `PositionClaimService::insertIntoGapAfter()`'s own key arithmetic.

**Compliance with what must remain true, verified:** identical to §12.2a's own list — `Δ`/never-earlier, ordering authority, `is_over_capacity` write-once, and the idempotency/row-lock contract are all untouched; this section changes only which clock-time value certain ranks use as their own `nominal_slot_time` input, plus (Decision A) the flat `Δ` term supplied pre-Start and (Decision B) that same input's placement relative to its own gap-mates.

### 12.3 Accumulating operational delay

> **Proposed v7 — pending approval: superseded by §12.2a for ordinary consultation slip.** Retained below as the record of the pre-v7 model. Under v7, `Δ` in the sense below is **narrowed** to carry only the §14.2 pause/resume contribution and the §12.3a frozen pre-start seed (see §12.2a's "kept as a flat, global term" note and §20.1 R11) — ordinary per-consultation slip no longer accumulates into a single scalar; it is expressed per-rank by §12.2a's recurrence instead.

Operational delay `Δ` accumulates whenever a consultation finishes later than the schedule assumed:

```
Δ ← Δ + slip                (for each consultation finishing late)
Δ ← Δ + interruption_time   (for each external interruption, §14)
```

`Δ` is **monotonically non-decreasing** within a session. It is never reduced — not by a fast consultation, not by a cancellation, not by a no-show, and not by an unfilled gap. This monotonicity is what mechanically guarantees invariant 7.

A consultation that finishes *early* does not decrease `Δ` and does not pull anyone forward. At most, it means the next patient is seen at their already-published Expected Time rather than later.

### 12.3a Pre-start delay — the doctor has not arrived

*(New in v5. This is a third source of `Δ`, and the only one that operates before any consultation exists.)*

§12.2 detects delay from consultations finishing late, and §14.2 from a session-wide pause. Neither can express the commonest delay of all: **the Planned Start has passed and the doctor has not begun.** There is no consultation to slip and no pause to measure, yet every patient in the session is already being kept waiting.

**Accrual, while the session has not been started.** Whenever `now >= Planned Start` and `actual_started_at` is unset:

```
pre_start_delay_minutes = floor( (now − Planned Start) in whole minutes / 5 ) × 5
```

This is a **derived value**, recomputed on each read. Nothing is written to the database while the session remains unstarted.

| Elapsed since Planned Start | Reported delay |
|---|---|
| 0–4 min | 0 |
| 5–9 min | 5 |
| 10–14 min | 10 |
| 15–19 min | 15 |

**Floor, not ceiling.** The delay is only reported once it has genuinely elapsed. A patient is never told the doctor is five minutes late one second after the hour. The value is monotonically non-decreasing in `now`, so it satisfies §12.6 by construction while it accrues.

**Freezing at Start.** When staff successfully start the session (§7.6), the pre-start delay is **frozen at the floor value last displayed** and becomes the session's initial `Δ`:

```
Δ_initial = floor( (actual_started_at − Planned Start) in whole minutes / 5 ) × 5
Δ         ← Δ_initial
```

Thereafter `Δ` grows only through §12.3's ordinary sources. The pre-start component is contributed **exactly once** and is never re-derived.

**Worked example — the approved reference case.** Planned Start `09:00`.

| Moment | Patient is shown | `Δ` |
|---|---|---|
| 09:00 | Doctor has not started. Delay 0. | — (not started) |
| 09:04 | Doctor has not started. Delay 0. | — |
| 09:05 | Doctor has not started. Delay 5. | — |
| 09:07 — staff press **Start** | Session started. | **`Δ = 5`** |

`Δ` is **5**, not 7. The frozen value is the floor step the patient was last shown, so no published Expected Time jumps at the instant of starting. The residual 2 minutes is not discarded — it surfaces naturally as slip on the first consultation via §12.2, so it is neither lost nor double-counted.

**Rejected alternative, recorded so it is not reintroduced.** Freezing `Δ` at the *exact* elapsed interval (7 minutes) was considered and **not** adopted: it would move every published Expected Time at the moment of starting, for no gain the slip mechanism does not already provide. Resetting `Δ` to zero at Start was also considered and **rejected outright** — it would move published times *earlier*, violating §12.6.

### 12.4 Propagation to later appointments

> **Proposed v7 — pending approval: superseded by §12.2a.** The flat propagation below (`initial_expected_time + Δ`, uniform across every remaining appointment) is replaced by §12.2a's per-rank recurrence. The monotonicity reasoning in this section (both inputs to the `max()` are non-decreasing, so the `max()` is structural rather than requiring stored state) **still holds** under v7 — §12.2a's compliance notes restate why — and the "no `published_expected_time` column" conclusion is unchanged (§20.2 F5 stands). Retained below as the record of the pre-v7 model.

For every appointment not yet seen:

```
expected_time = max( previously_published_expected_time,
                     initial_expected_time + Δ )
```

The `max(...)` is not decoration — it is the enforcement point for the never-earlier rule. Even if some input changed such that the computed value would be lower, the previously published value stands.

**No `published_expected_time` column exists, and none is required.** *(New in v5, and load-bearing — a future editor must not "fix" this by adding storage.)*

Read naively, the `max(...)` implies persisting what each patient was last shown. It does not, because **both of its inputs are already monotonically non-decreasing for a fixed booking**:

- `Δ` never decreases — §12.3 states this explicitly, and §12.3a's floor accrual preserves it.
- A booking's position never moves. Nobody is ever renumbered or re-keyed (invariant 5, invariant 12); an insertion ahead of a patient can only push them later, never earlier.
- `D` is frozen per session (§12.1), so the spacing term cannot shrink.
- `S` is the Planned Start, which does not move.

Since `expected_time = f(position, Δ)` is non-decreasing in both arguments and neither argument ever decreases, the computed value **cannot** come out lower than it did before. The `max(...)` is therefore an **invariant the design already satisfies structurally**, not a comparison against stored state.

This is a deliberate design property and must be defended as one. If any future change makes `Δ` reducible, makes a position movable, or unfreezes `D`, this reasoning collapses and the never-earlier rule would need explicit storage to hold. The monotonicity property test in §21.4 exists precisely to catch such a regression.

### 12.5 Recalculation triggers

Expected Times for later appointments are recalculated when:

1. **The queue changes** — an insertion, a manual addition, or a cancellation alters what lies ahead of a patient.
2. **A delay is detected from actual completion times** — §12.2.
3. **An emergency patient is treated outside the primary queue** — §14.
4. **An external interruption pauses consultations** — §14.
5. **The session is started** — the Pre-Start Delay is frozen into `Δ` (§12.3a, §7.6). *(New in v5.)* While the session remains unstarted, the pre-start delay is derived on read and needs no trigger; this trigger fires once, at the transition.

**No double-counting.** An out-of-turn consultation is **not** recalculated twice. It does not trigger its own immediate recalculation pass; its effect is absorbed through the **next normal completion** via the actual-end-time path in §12.2. There is one delay pipeline, not two.

### 12.6 The never-earlier rule

**Expected Time may remain unchanged or move later. It must never move earlier, and it must never pull an appointment forward.**

This holds for every trigger and every event without exception, including: a cancellation, a no-show, an unfilled operational gap, a run of unusually fast consultations, a patient consulted out of turn, and a session that has passed its planned end. A patient who has been told a time will never be told an earlier one.

**Amendment 2026-09-24 — template edits may move Expected Time earlier for strictly future sessions only.** This is the sole exception to §12.6. When the 2026-09-24 template-edit cascade in §6.3.2 touches an already-materialized session whose `session_date` is strictly later than today in the clinic's timezone, the affected future appointments may receive earlier or later derived Expected Times from the updated snapshot. This exception does not apply to today's session and does not ask whether today's session has started or has bookings; today is outside the cascade entirely. The implementation must centralize that strict-future-date test and route every earlier-movement allowance through it.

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

> **Proposed v7 — pending approval.** Under §12.2a's cascading model, this is expressed precisely as: the emergency consultation extends `effective_finish` of whichever rank immediately precedes the next normal rank, exactly as an ordinary in-queue consultation's own overrun would. See §12.2a's reconciliation note.

### 14.2 External interruption that stops consultations

*(Revised again 2026-08-22 — this reverses the prior revision on the same date, which required manual entry. See the change-log note in §22 for why.)* When consultations stop for a period — an emergency outside the clinic, or any external cause — the interruption is bounded by two events the clinic employee already performs deliberately: pressing **pause**, and later pressing **resume** (§7 of `STAFF_API_DOCS.md`'s session lifecycle). **The interruption's duration is computed automatically as the elapsed time between the pause action and the resume action.** This is not an estimate or an inference from unrelated appointment data — it is a direct measurement of two explicit, staff-initiated timestamps that already exist as operational events, not a number typed in by the employee and not a guess derived from the general delay-detection mechanism in §12.2.

- The computed duration is applied as a delay to the affected appointment and to all subsequent Expected Times: `Δ ← Δ + interruption_time` (§12.3), where `interruption_time = resumed_at − paused_at`.
- **Every completed interruption contributes exactly once to the accumulated delay applied to subsequent Expected Times.** It is added at the point the interruption is recorded as complete (i.e., at resume), and never re-applied.
- Every appointment after the interruption moves later by that duration. None moves earlier.
- **The interruption does not change queue numbers or reorder patients.** The queue's order and every assigned number are untouched. An interruption delays the session; it does not reorganize it.
- This mechanism is deliberately **separate from and does not overlap with** the general slip-based delay detection in §12.2. §12.2 detects delay from consultations finishing later than assumed; this section detects delay from a session-wide pause. The two are independent sources feeding the same accumulator `Δ` (§12.3), not alternative ways of computing the same thing — an interruption's duration is not additionally inferred a second time from the slip of whichever consultation follows it.

**Persistence — resolved in v5.** The two source timestamps are recorded on the existing `session_adjustments` table: a pause writes a row with `action = 'pause'` and `occurred_at`, and the matching resume sets `resolved_at` on that same row. The duration is `resolved_at − occurred_at`, derived on demand and never stored as a separate value. No `paused_at`/`resumed_at` columns are added to the session. See §20.

> **Proposed v7 — pending approval.** This mechanism, and its write to `Δ` (`session_visits.accumulated_delay_seconds`), is **retained as-is** under §12.2a's cascading model — it remains the one source that still adds a flat, session-wide term (applied to every rank's `nominal_slot_time`), rather than being expressed per-rank like ordinary consultation slip. See §12.2a's explicit justification for keeping this source flat, and §20.1 R11.

---

## 15. Session Continuation After the Planned End, and Completion Timing

The session **continues until all its appointments are complete**, even after the planned end time has passed.

- The planned end is a reference, never a deadline **for running long**.
- Nothing auto-cancels or auto-closes a session for passing it, and no booking is refused merely because it has passed.
- **No warning is required** for exceeding the planned end. A "past planned end" indicator is informational only and blocks nothing.

The operational controls are simply: how many appointments the day allows, and how many are actually booked.

> **Amended 2026-09-20 — early completion now also waits for the planned end.** Every statement above governs a session **running long** and is unchanged. It previously also read "nothing auto-completes... for passing the planned end" in a way that was read, and documented elsewhere (`STAFF_API_DOCS.md` §7.5), as covering the opposite direction too: a session whose appointments finished **before** the planned end completed immediately, "not the clock... even hours before its scheduled end." That half is withdrawn by explicit product-owner decision. **Session completion now requires all three of the following, not two:**
>
> 1. The session has, and has always had, at least one appointment (unchanged).
> 2. No appointment remains in a non-terminal state — `booked`, `called`, `in_progress`, `deferred` (unchanged).
> 3. **`now >= session.end_time`, the planned end** (new).
>
> A session whose work finishes early **waits** — it stays `open` (or `paused`) with every appointment terminal until the planned end arrives, at which point it completes without any further staff action. A session whose work is not yet done still behaves exactly as before: it runs past the planned end for as long as it takes, with no deadline, no refusal, and no warning. Only the "completes regardless of the clock" half of the old rule is reversed; "never a hard deadline" is not.
>
> **Mechanism.** The derivation still runs inside the same transaction as the triggering appointment write, under the session's row lock (`SessionLifecycleService::completeIfFinished()`), which now checks condition 3 in addition to 1 and 2 — this alone is sufficient whenever the planned end has already passed by the time the last appointment turns terminal, exactly as today. It is **not** sufficient when every appointment is already terminal *before* the planned end arrives, since nothing appointment-shaped happens at the moment the clock later catches up to re-trigger the check. A periodic sweep (`sessions:complete-finished`, every minute) covers that case by re-running the identical derivation against `open` sessions with no non-terminal appointment remaining — it is a second **trigger**, not a second **rule**: the three conditions above are the only test, evaluated the same way regardless of which trigger asked.
>
> **A new appointment added while a session is "waiting on the clock" reopens condition 2 immediately**, exactly as it would at any other time — condition 2 is recomputed from live data on every evaluation, never cached, so staff adding a walk-in after the planned end (§9, §7.4) correctly keeps the session open until that appointment is also resolved.
>
> **Paused sessions.** Condition-1/2 eligibility is unchanged — `completeIfFinished()` still runs against `open` or `paused` sessions alike, so a paused session whose appointments are all terminal and whose planned end has already passed still completes the next time anything re-evaluates it. The periodic sweep, however, is scoped to `open` sessions **only** — a paused session is not swept by the clock. This is a deliberate, narrower choice for the new trigger than for the existing mutation-triggered one: pausing means "temporarily not running," not "finished." `resume()` does not itself call the derivation — it only returns the session to `open`, making it eligible for the sweep again — so such a session completes on the very next tick after being resumed, not at the instant of resuming, and never while still paused.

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

**Scope, extended in v5.** The contract now covers **booking creation and the Start Session action** (§7.6). Note that Start is *additionally* idempotent as a state transition in its own right — a repeat Start returns the existing state even with no key supplied. The two mechanisms compose; neither substitutes for the other.

Idempotency is required in addition to, not instead of, transactional safety: booking creation must also be race-safe against concurrent requests for the same session (invariant 14).

**Concurrency rule, approved in v5.** Booking creation and session start each acquire a **row lock on the session** as the first act inside their transaction, held until commit. Every capacity count, position claim, and `is_over_capacity` evaluation is performed *inside* that lock; a count read before acquiring it is worthless. This is what guarantees that two patients competing for the last position cannot both succeed, and that `actual_started_at` is written exactly once. The unique constraint on `(session, internal key, active)` is a database-level backstop against a logic regression, not the primary mechanism — a constraint violation surfaces as a server error rather than a clean refusal, so it must never be the thing relied upon.

**Persistence — resolved in v5.** Keys and their results are stored in a dedicated `idempotency_keys` table, unique on `(key, endpoint, clinic, actor type, actor id)` — matching the scope rule above — carrying a request hash for payload comparison, the original response status and body, and an expiry. Expired rows must be pruned; retention is 24 hours. See §20.

---

## 18. Capacity and Over-Capacity Notification

### 18.1 Capacity bases

| Basis | Definition | Governs |
|---|---|---|
| Total Appointment Capacity (`C`) | Session's configured planned total | Over-capacity determination |
| Advance Quota (`Q`) | Maximum ceiling on Advance bookings | How many Advance bookings may be accepted |
| Daily Capacity (`DC`) | `C − A` (§6.1) | How many Daily bookings may be accepted |

### 18.2 Over-capacity count

Over-capacity is **total-based**, and **origin-independent**:

```
over_capacity_count = max(0, active booked visits − Total Appointment Capacity)
```

An **active** appointment is one that is neither cancelled nor deleted (Booking Policy §2). Reported as zero rather than negative when the session is within capacity.

**Total Appointment Capacity is always configured.** *(Amended in v6.)* `max_patients` is `NOT NULL` with a default, so there is no unlimited session and no second branch of this formula. The earlier "0 when capacity is not configured" case is withdrawn — it described a state that can no longer exist, and one that had no placement map (§6.3.2) and so could never have taken a booking.

**Origin is irrelevant.** The count is a property of the session, not of who filled it. It makes no distinction by creator, channel, interface, booking origin, or whether an override was used. A patient booking, a secretary walk-in, a mobile booking, and an administrative addition each count exactly one.

**`over_capacity_count` is a live derived value and is NEVER persisted.** *(Emphasised in v5.)* It is computed from the current database state every time it is needed, and therefore always reflects present operational reality:

- There is **no `over_capacity_count` column** on `visits`, on the session, or anywhere else. Adding one is forbidden — see §20.
- An API response **may** return a computed value. That is a projection of live state, not storage, and must never be mistaken for a field.

**Worked example — the approved reference case.** `Total Appointment Capacity = 10`.

| Event | Active booked visits | `over_capacity_count` |
|---|---|---|
| Session over-filled by staff | 12 | **2** |
| One visit cancelled | 11 | **1** |
| Another visit cancelled | 10 | **0** |

Every historical `is_over_capacity` flag on those visits is **unchanged** throughout. The two values move independently, by design.

**Amendment note (2026-08-22).** This supersedes the earlier Daily-based formulation (`current Daily − maximum Daily`). Over-capacity is measured against the session's total planned capacity, not against the Daily allowance.

### 18.3 Two distinct notions — do not conflate

*(Sharpened in v5. v1–v4 said the per-booking flag was "historical fact, fixed when the booking is created" without ever stating **which** fact. It is now defined exactly.)*

**The per-booking flag — `visits.is_over_capacity`** is an **immutable snapshot of the session's capacity state at the exact moment that Visit was created**, evaluated transactionally:

```
is_over_capacity = ( active booked visits INCLUDING THE NEW VISIT
                     > Total Appointment Capacity )
```

The booking that *takes* the session past capacity is flagged; so is every booking created while it is already past. Note the strict `>`: a booking landing exactly **at** capacity is not over capacity.

*(Amended in v6: the former `IS NULL → false` branch is withdrawn. Capacity is mandatory, so the comparison always has both operands.)*

It must **never** be recalculated, and never changes when:

- another visit is cancelled;
- another visit is created;
- `max_patients` or any other capacity configuration changes;
- the queue changes in any way.

It is **not** the current live capacity state, and it is **not** a marker meaning "an override was used" — though in practice only a staff booking can ever produce a `true` value, since a patient booking that would exceed capacity is refused outright (§18.4).

**The session over-capacity count** is the live computed value of §18.2. Never stored.

| | `visits.is_over_capacity` | `over_capacity_count` |
|---|---|---|
| Nature | Immutable historical snapshot | Live derived value |
| Scope | One booking | One session |
| Computed | Once, at Visit creation, under lock | On every read |
| Persisted | **Yes** — a column on `visits` | **Never** |
| Changes later | **Never** | Whenever active bookings change |

**One session-level source of truth.** *(New in v5.)* Any session-level duplicate of over-capacity state is **removed**, and none may be reintroduced. A stored boolean on the session would be a second, staler answer to a question §18.2 already answers correctly from live data. The concept exists exactly once per booking (`visits.is_over_capacity`) and exactly once per session (the derived count). See §20.

### 18.4 Notification behavior — and the staff/patient divergence

**Staff — warned, then proceeds on explicit confirmation.** When a clinic employee adds a patient and the result would exceed capacity, the system must:

1. Inform the employee that the session is over capacity;
2. **Display how many appointments exceed the configured capacity**; and
3. Create the booking **only after the employee explicitly confirms**.

The warning must carry enough for the employee to decide, and should present **both the current and the resulting figures** so no arithmetic is left to the interface:

```
Total Appointment Capacity:                    10
Current active bookings:                       12
Current over-capacity:                          2
If this booking is confirmed — bookings:       13
If this booking is confirmed — over-capacity:   3
```

The addition is **never silently rejected** for being over capacity, and never silently accepted either. On confirmation the figures are **recomputed under the session lock** — the client's earlier view is never trusted — and the resulting Visit is stamped per §18.3.

**Patients — refused.** A patient booking that would exceed capacity is **refused**. No Visit is created, not even a provisional or temporary one; no position is claimed; no queue number is assigned; and no capacity state is mutated. **Patients have no override**: the confirmation path above does not exist for them, and no client-supplied flag may unlock it (invariant 9).

### 18.5 Over-capacity warning history — approved: not stored

*(New in v6. This resolves the optional item carried by §20.4 in v4 and v5.)*

**No history of over-capacity warnings is retained.** There is no warning log, no warnings table, and no per-warning record of what an employee was shown or when they confirmed it.

The two values in §18.3 are sufficient and are the **only** record of over-capacity:

- **`visits.is_over_capacity`** — the immutable per-booking snapshot. It already answers, permanently, "was this session over capacity when this booking was made?", which is the reporting question a warning log would have been kept to answer.
- **`over_capacity_count`** — the live derived value, which answers "is this session over capacity now?".

A warning log would add a third representation of the same fact, and a third opportunity for it to disagree with the other two. It is also unnecessary: because a patient booking that would exceed capacity is refused outright (§18.4), **every** `is_over_capacity = true` row is by construction a booking a staff member confirmed knowingly. The flag therefore already identifies the override, without a separate record of the warning that preceded it.

Consistent with §19, no audit trail is required for the override decision itself.

---

## 19. Explicitly Out of Scope

| Item | Status |
|---|---|
| **Booking cutoff window** | Considered and dropped (§16). Not to be reintroduced. |
| **`no_show_score`** | **Reserved for future development, entirely unused.** No scoring, increment, decay, or prioritization behavior exists or may be implemented. It must not influence any rule and must not appear in any API response. |
| **Time zones beyond date interpretation** | Not modeled. The clinic timezone is respected for interpreting dates and times; no further timezone mathematics. |
| **Breaks within a session** | Not modeled. |
| **Provider unavailability windows** | Not modeled. |
| **Audit trail for placement, postponement, and override decisions** | Not required. *(v5: formerly worded "queue-run and override decisions"; the queue run no longer exists. v6: postponement added — §11a.4.)* |
| **History of over-capacity warnings** | **Not stored.** Approved in v6 — see §18.5. |
| **Historical/dynamic ratio learning** | Explicitly excluded. Ratios are fixed (§6.2). |
| **Audit of who started a session** | Not required. `actual_started_at` records *when*, never *who* (§7.6). No `started_by_staff_id` exists. |
| **Automatic or scheduled session start** | Forbidden, not merely out of scope (§7.5, §7.6). |
| ~~**All database-schema changes**~~ | **No longer excluded, as of v5.** The schema this specification requires is stated in §20. |

---

## 20. Data-Model Requirements

*(Replaces the "Open Questions — UNRESOLVED" section of v1–v4. All four persistence items listed there are now specified below, and no blocking algorithm question remains.)*

This section states **what the data model must support**. It does not write migrations.

### 20.1 Required — already specified by earlier sections

| # | Requirement | Section |
|---|---|---|
| 1 | `visits.queue_number` must be **nullable**, to represent a booking awaiting call-time assignment. | §5 |
| 2 | `visits` carries an integer **internal ordering key** (`sort_key`), unique per active booking within a session, wide enough that positions in steps of 1000 cannot overflow. | §8.2 |
| 3 | `visits.attendee_name_normalized`, always populated, with the session unique constraint re-scoped to include it. | §4.1 |
| 4 | An **idempotency key store**, unique on `(key, endpoint, clinic, actor type, actor id)`, holding a request hash and the original response, with expiry and pruning. | §17 |
| 5 | Pause and resume timestamps on `session_adjustments` (`action = 'pause'`, `occurred_at`, `resolved_at`). | §14.2 |
| 6 | **`actual_started_at`** on the session — nullable; null means not started. | §7.6 |
| 7 | **Accumulated delay** on the session, seeded by the frozen Pre-Start Delay and grown by slip and interruption. | §12.3, §12.3a |
| 8 | **Consultation duration snapshot** on the session, so `D` cannot shift mid-session. | §12.1 |
| 9 | `visits.is_over_capacity` — retained, written exactly once at creation, never updated thereafter. | §18.3 |
| R10 | *(Proposed v7 — pending approval.)* **`v_sv_sk_uq` re-scoped** from `(session_visit_id, sort_key, is_active)` to `(session_visit_id, sort_key, is_live)`, and **`is_live`'s generated-column definition widened** from `IF(deleted_at IS NULL AND status <> 'cancelled', 1, NULL)` to also exclude `no_show` — so a `cancelled`, `no_show`, or same-day-postponed-away (cancelled-in-place) visit no longer blocks a live replacement from claiming its exact `sort_key`. | §8.3 (v7 amendment) |
| R11 | *(Proposed v7 — pending approval.)* **`session_visits.accumulated_delay_seconds`'s meaning is narrowed**, with no DDL change: it carries only the §14.2 pause/resume contribution and the §12.3a frozen pre-start seed. Ordinary per-consultation slip is computed on read from `visits.started_at`/`ended_at` via §12.2a and is no longer written into this column. | §12.2a |
| R12 | **v7.2, approved; narrowly amended v7.4 (2026-09-25).** `visits.requested_slot_time` — nullable `datetime`, populated only when the creating request carried an explicit `requestedTime`/`targetTime` (a directed slot claim or a gap insertion; never an ordinary forward-search booking). An *input* to Expected-Time derivation, not a stored Expected Time (§20.2 F5 is not violated), and never read by placement, ordering, or capacity logic (§12.7 rule 9). Immutable once set, with exactly one narrow exception: a strictly-future template-edit cascade (§6.3.2) shifts it by the session's own `start_time` delta. | §12.2b |

### 20.2 Forbidden — must not be added

These are decisions *against* storage, recorded so they are not introduced later by someone who assumes they were overlooked.

| # | Must **not** exist | Why |
|---|---|---|
| F1 | **`over_capacity_count`**, on any table | Live derived value (§18.2). A stored copy would be a second, staler answer. |
| F2 | **A session-level over-capacity boolean** | Removed in v5. The concept exists once per booking and once as the derived count (§18.3). No duplicate may be reintroduced under any name. |
| F3 | **`started_by_staff_id`**, or any actor field on session start | No audit trail is required (§19). Must not appear in schema, request, or response. |
| F4 | **`daily_window_released_at`**, or any "Advance released to Daily" state | There is no release step. §6.3.2 reserves nothing, so there is nothing to release. |
| F5 | **`published_expected_time`**, or any stored Expected Time | Monotonicity is structural (§12.4). Expected Time is never stored as truth. |
| F6 | **A persisted position map** | The map is a pure function of two immutable integers (§6.3.2); claims are recoverable from the internal keys. |
| F7 | **Any queue-run state marker** | There is no queue run (§7.3, §7.5). |
| F8 | **An over-capacity warning log or warnings table** | Approved in v6 — §18.5. `visits.is_over_capacity` and the derived count are the only record; a log would be a third representation of the same fact. |

### 20.3 Governance constraints on existing columns

| # | Constraint |
|---|---|
| G1 | Once a session holds any active booking, its **Total Appointment Capacity and Advance Quota are immutable**. Changing either would shift the placement map and renumber patients (§6.3.2). |
| G4 | **Total Appointment Capacity is mandatory.** `max_patients` is `NOT NULL` with a default on both `schedule_templates` and `session_visits`. An unlimited session has no placement map (§6.3.2), so the state is removed rather than special-cased, and no layer may reintroduce it by allowing a null. *(Added in v6.)* |
| G2 | `visits.is_over_capacity` is **write-once**. No update path, no admin edit, no backfill, no repair job may alter it after creation (§18.3). |
| G3 | The session's consultation-duration snapshot is **write-once** for the same reason (§12.1). |
| G5 | *(Proposed v7 — pending approval.)* **`v_sv_qn_uq` (the `queue_number` uniqueness constraint) must NOT be re-scoped to `is_live`.** It stays scoped to `is_active`, so a `cancelled`/`no_show`/postponed-away visit keeps exclusive, permanent claim to its own `queue_number` (§11, invariant 10) even after R10 lets a live replacement reuse its `sort_key`. A future editor must not "fix" `v_sv_qn_uq` into consistency with the re-scoped `v_sv_sk_uq` — the two constraints are deliberately scoped differently, for different reasons. |

### 20.4 UNRESOLVED — none

**No UNRESOLVED item remains in this specification.** Every rule stated here is approved and may be implemented.

Both items that stood open at v5 were resolved in v6:

| Former item | Resolution |
|---|---|
| The **postponement** rule | **Approved — §11a.** Same-day or different-day; a new internal key routed through the existing gap-insertion and slot-claim mechanisms; `queue_number` unchanged for same-day and reassigned by the target session's rules for different-day; group postponement by time range, either shifted later in place or cancelled and re-booked in the target session; three hard rejection cases; explicit staff confirmation; no audit trail |
| Whether **over-capacity warnings** are retained for reporting | **Approved — §18.5. They are not stored.** `visits.is_over_capacity` and the derived `over_capacity_count` are the only record |

Postponement requires **no new storage.** The existing `session_adjustments` table already carries the `postpone_selected` and `postpone_day` actions, and `adjustment_affected_visits` already carries `new_queue_number` and `new_session_visit_id` — which map exactly onto §11a's two cases: same-day postponement leaves `new_queue_number` unset because the number does not change, and different-day postponement records both the new session and the number assigned in it. No table, column, or index is added by §11a, and §18.5 adds none by construction.

Sections outside this specification may still carry their own open questions — for example, whether `daily_booking_closes_minutes_before` is repurposed or retired (`STAFF_API_DOCS.md` §5.1). Those are configuration questions, not scheduling rules, and they block nothing here.

---

## 21. Proposed Acceptance Criteria and Test Scenarios

### 21.1 Distribution and the placement map
- Advance bookings are **not** allocated to consecutive leading positions; their positions and initial Expected Times spread across the session span.
- **The accumulator invariant:** for any `A ≥ 0` and `DC ≥ 0`, running the §6.3.1 accumulator over `1..(A+DC)` labels exactly `A` positions Advance and exactly `DC` positions Daily. Property-test this across a wide range of `A`/`DC` pairs, not just the worked example.
- Fractional allocation resolves in Daily's favour (the `floor` in §6.3.1).
- Daily Capacity equals `C − A` measured at window-open, not `C − Q`.
- Unused Advance allocation becomes available to Daily.
- `Q` is enforced as a ceiling on Advance bookings.
- Exactly one Advance appointment is placed at the session midpoint; zero Advance appointments means every appointment is Daily. *(Confirmed already correctly implemented, v7 drafting pass: `DistributionCalculator::distribute()`'s `allDaily()` branch fires exactly when `$advanceCount === 0`. No specification or code change proposed — recommend confirming this scenario has explicit regression coverage so Decisions 1–3's changes cannot silently break it.)*
- **The placement map is stable across arrivals:** booking the 1st, 2nd, and *n*th Advance appointment into a session never changes any earlier booking's position or number. *(This is the test that would have caught the naive "recompute from live `A`" implementation.)*
- **The map reserves nothing:** a Daily booking made after the window opens may claim an unfilled Advance-labelled position.
- **No queue run exists:** there is no scheduled command, no queue-run job, and no schedule entry that assigns numbers. Assert this structurally, not only behaviourally.

### 21.2 Queue-number stability and the three placement routes
- **A booking that claims a slot receives its `queue_number` in the creation response**, immediately and permanently.
- A gap insertion (§8.5) receives **no** number at creation and is shown the approved non-final copy; it receives its number when called.
- No patient is ever shown a number that later changes.
- **Session start assigns no number and changes no number.**
- A slot claim (§8.4 — patient post-start Daily booking, staff route b, or staff route c) takes an unclaimed pattern position and changes no existing number or key.
- Staff route (c), with no time given, always resolves to the first unclaimed slot **at or after the current moment** — never one whose nominal time has already passed.
- Staff route (b), with a time given that maps to an already-elapsed unclaimed slot, falls back to route (c)'s forward search rather than producing a past Expected Time.
- A gap insertion (§8.5, route a) changes no existing number or key, though it may shift later Expected Times.
- A 4th gap-insertion request between the same two neighbours is rejected with a clear error; the first 3 succeed.
- A slot claim is never rejected by the 3-per-gap cap — only Daily Capacity bounds it (for a Daily-labelled or unfilled Advance-labelled slot).
- With a 1000-wide internal-key gap and the 3-per-gap cap, no gap ever exhausts its key space — no rebalance mechanism exists or is invoked.
- A same-day-cancellation gap-fill routes on the replacement's own merits (a fresh gap insertion or slot claim); it never reuses the cancelled visit's own internal key.
- A cancelled patient retains their number; the sequence legitimately has gaps.
- Every status transition, including `deferred` and "consult this patient now", leaves all numbers untouched.

### 21.3 Daily window
- The opening time honours the clinic's configuration, whether one day before or same day.
- The window closes at the earliest of midpoint, staff stop, and Daily Capacity reached.
- The window auto-closes at the midpoint when still open, and the midpoint is computed from the **planned** duration regardless of whether the session started late — including when it has not started at all.
- The window's open/closed state has no effect on session start, and session start has no effect on the window.
- Staff manual additions succeed after the window has closed **and before it opens**.
- **A patient cannot create a Daily booking before the window opens**, under any circumstances — including when Daily capacity is plentiful and the session is otherwise eligible.
- A patient booking for today **before** the window opens is `advance` when Advance capacity remains, and is **refused** when it does not.
- A patient booking for today **after** the window opens is `daily`.
- A patient booking for a **future** session is always `advance`.
- **Availability responses do not expose Daily capacity as bookable before the window opens**, and never present it as reserved or held.
- **A staff booking is not automatically Daily:** a staff booking made before the window opens is `advance`.

### 21.4 Expected Time — the critical suite
- **Monotonicity property test:** across long randomized sequences of completions, cancellations, no-shows, insertions, out-of-turn consultations, and interruptions, **no appointment's Expected Time ever decreases.** This is the single most important test in the specification.
- A late completion propagates its slip to all later appointments.
- An early completion propagates nothing and pulls nobody forward.
- A cancellation advances nobody.
- A no-show advances nobody.
- An unfilled gap advances nobody.
- An interruption's duration, computed as `resumed_at − paused_at`, adds its full value to all later appointments, exactly once per completed interruption — never re-derived a second time from the following consultation's slip (§12.2 and §14.2 are independent, additive sources of `Δ`, not alternative computations of the same delay).
- An out-of-turn consultation triggers no immediate recalculation, and its cost appears via the next normal completion — counted once, never twice.
- Sorting is never performed on Expected Time.
- **No two appointments ever share an Expected Time**, including immediately after a staff-directed insertion.
- Consecutive Expected Times are never closer together than the governing consultation duration.
- A recalculation never changes queue order, `queue_number`, or the internal ordering key — only the derived time values.

> **Proposed v7 — pending approval. New scenarios for the §12.2a cascading model, folded into this same monotonicity suite rather than tested in isolation** (consistent with how §21.12's postponement scenarios are already folded in here):
> - **Ordinary cascade:** a consultation's slip propagates to the immediately following claimed appointment when that appointment's own nominal slot is earlier than the new `effective_finish` — reproduce the §12.2a worked example's first row exactly.
> - **Full absorption by a natural gap:** a later appointment whose own nominal slot already exceeds the incoming `effective_finish` does not move, and nothing after it moves either — reproduce the worked example's second and third rows exactly, including the "cascade fully absorbed two steps later" case.
> - **Delay large enough to reach a non-consecutive appointment:** a slip large enough that `effective_finish` still exceeds a nominal slot two or more naturally-slack positions ahead reaches exactly that far, with no explicit "how far" branch in the implementation — property-test across a range of slip sizes and gap widths.
> - **Live in-progress overrun before completion:** reading Expected Time for the rank after the current `in_progress` visit, while that visit is still running past its own `finish()`, reflects the live `now`-based term (§12.2a case 2) without waiting for completion — and stops reflecting it (freezing to the real `ended_at`) the instant the visit actually completes.
> - **Interaction with a gap-inserted key:** a gap-inserted appointment (rank-only, no slot term) still participates in the cascade correctly as both a predecessor and a successor rank.
> - **Interaction with the §8.3.1 append-past-the-map case:** an appended key (rank-only) is likewise a correct participant in both directions.
> - **Interaction with pause/resume:** an interruption's flat contribution (§14.2, unchanged) composes correctly with the per-rank cascade — assert the two sources are additive and neither masks the other.

### 21.5 Late patients and out-of-turn consultation
- A late patient keeps their number, is internally represented as `deferred`, and is not auto-moved or auto-marked no-show.
- The Staff API exposes `deferred` directly; the Patient API exposes a safe representation (e.g. "late"), never the raw internal term.
- "Consult this patient now" changes status only — no number, no internal key, nobody else affected.
- The system never automatically changes a late patient's queue position or automatically inserts them into consultation — only an explicit staff action does either.

### 21.6 Capacity
- Over-capacity count is total-based and never negative in display; it is `0` when capacity is unconfigured.
- A booking landing **exactly at** capacity is accepted and is **not** flagged over capacity (the strict `>` of §18.3).
- A **patient** booking that would exceed capacity is refused with **no Visit created** — verify no row exists, no position was claimed, and no number was issued.
- A **staff** booking that would exceed capacity returns the warning with both current and resulting figures, and creates nothing until confirmed.
- On confirmation, the booking succeeds and its `is_over_capacity` is `true`.
- The per-booking flag survives later capacity-configuration changes unchanged.
- **The per-booking flag never changes** after creation — not when another visit is cancelled, not when another is created, not when `max_patients` changes.
- **`over_capacity_count` tracks live state:** the 12 → 2, cancel → 1, cancel → 0 reference sequence of §18.2, with every historical flag unchanged throughout.
- **`over_capacity_count` is not a database column** anywhere. Assert structurally.
- **No session-level over-capacity boolean exists** (§20 F2).
- Capacity is origin-independent: bookings by patient, secretary, mobile, and web each count exactly one.

### 21.7 Session continuation and completion timing
*(Amended 2026-09-20.)*
- A session past its planned end with outstanding work continues accepting work and completing appointments; nothing auto-cancels it, and no warning is emitted.
- All appointments turning terminal **before** the planned end leaves the session `open` (or `paused`), not `completed` — immediately after the last one resolves.
- The same session completes automatically once the clock reaches the planned end, via the periodic sweep, with no further appointment activity.
- All appointments turning terminal **at or after** the planned end has already passed completes the session immediately, in the same transaction — no sweep needed.
- A walk-in added while a session is waiting on the clock (all-terminal, planned end not yet reached) reopens condition 2 and correctly keeps the session open until it too resolves.
- An empty session (never booked) is never completed, regardless of the clock — unchanged.
- A `paused` session with all-terminal appointments and an elapsed planned end still completes the next time the mutation-triggered path evaluates it (e.g. on resume), but is not itself swept by the periodic clock trigger.

### 21.8 Idempotency and concurrency
- A replayed idempotency key returns the original booking, not a duplicate.
- The same key with a **different payload** returns a conflict and modifies nothing.
- Concurrent creations for one session never collide.
- **Two concurrent patients competing for the last position: exactly one succeeds and one is refused.** Neither may claim the same position, the same internal key, or the same queue number.
- Concurrent insertions between the same two neighbours never produce a duplicate or mis-ordered internal key.
- Concurrent staff over-capacity confirmations each compute their own `is_over_capacity` correctly against the state they actually committed against.
- Capacity is counted **inside** the session lock — a test that reads capacity before locking must fail.

### 21.10 Session start
*(New in v5.)*
- A Start request **before** the Planned Start is rejected with a validation error naming the planned time; `actual_started_at` remains null and nothing else changes.
- A Start request **exactly at** the Planned Start succeeds, with delay `0`.
- A Start request **after** the Planned Start succeeds and freezes the floor-rounded delay.
- **The reference case:** Planned Start `09:00`, Start pressed `09:07` → frozen delay is **5**, not 7.
- A Start against a `completed` or `cancelled` session is rejected.
- **A repeat Start returns success with the existing state, including with no `Idempotency-Key` supplied**, and does **not** rewrite `actual_started_at`.
- **Concurrent Start requests write `actual_started_at` exactly once**; the loser observes and returns the winner's value.
- **No actor is recorded**: no `started_by_staff_id` appears in the schema, the request, or any response.
- Starting the session assigns no number, changes no number, reorders nobody, and re-keys nobody.
- Before Start, patients are shown a not-started state; the state must not imply examinations are underway merely because the Planned Start passed.
- Bookings continue to be accepted while the session is unstarted.

### 21.11 Pre-start delay
*(New in v5.)*
- Floor steps: elapsed `0, 4, 5, 9, 10, 14, 15` minutes → reported `0, 0, 5, 5, 10, 10, 15`.
- The reported delay never decreases while the session remains unstarted.
- Nothing is written to the database while the session is unstarted — the value is derived on read.
- The frozen delay contributes to `Δ` **exactly once**; it is never re-derived after Start.
- The residual sub-step remainder is not discarded twice and not double-counted — it surfaces once, as slip on the first consultation (§12.2).

### 21.12 Postponement (§11a)
*(New in v6.)*

**Single patient**
- A postponed patient receives a **new** `queue_number` in both cases, assigned by the destination session's normal rules — same-day included *(amended 2026-09-12; v6 kept the number for a same-day move)*.
- The appointment they leave behind is **cancelled in place** and keeps both its internal key and its own `queue_number`, so its slot stays reserved and nobody behind it advances.
- A postponement whose new position falls between two already-claimed appointments is a **gap insertion** and **is** subject to the 3-per-gap cap; a 4th between the same two neighbours is rejected.
- A postponement whose new position maps to an unclaimed slot is a **slot claim** and is **not** capped.
- **No other patient is renumbered or re-keyed** by any postponement.
- Gaps left in the number sequence by a departing patient are legitimate and are not closed up.

**Group**
- A group selected by time range and shifted later within the same session preserves relative order and changes **no** `queue_number`.
- A group postponed to a different day is cancelled in the source session and re-booked in the target, and is subject to the target's capacity, channel, and placement rules — including being refused when the target cannot take it.

**Rejections — each must fail clearly, never partially apply**
- Postponing to a time **earlier than any affected patient's already-published Expected Time**.
- Postponing from a `completed` or `cancelled` session.
- Postponing an appointment whose status is `completed` or `no_show`.

**Invariants under postponement**
- **No affected patient's Expected Time ever moves earlier** — include postponement in the §21.4 monotonicity property test rather than testing it only in isolation.
- **A gap left by a postponed patient pulls nobody forward** (§13).
- Order is recomputed from the internal key alone; a recalculated Expected Time never implies a different order (§12.7).
- The change is applied only after **explicit staff confirmation**; an unconfirmed request changes nothing.
- **No actor is recorded** for the postponement.

### 21.13 Over-capacity warning history (§18.5)
*(New in v6.)*
- **No warning log or warnings table exists.** Assert structurally, as for §20.2's other forbidden items.
- Over-capacity reporting is satisfiable from `visits.is_over_capacity` alone, with no other source.
- Every `is_over_capacity = true` row corresponds to a staff-confirmed booking, because a patient booking that would exceed capacity is refused outright (§18.4).

### 21.14 No Expected Time in the past (§8.3.1, §8.4, §8.5)
*(New in v6.4.)*
- A manual booking's `requested_time`, already elapsed at request time, is refused with `REQUESTED_TIME_IN_PAST` — for a slot it would have claimed directly (route b) and for a slot it would have gap-inserted into (route a) alike. No Visit is created.
- A same-day postponement's `target_time` (single mode) or `shift_minutes`-derived time (group mode), already elapsed at request time, is refused with `POSTPONE_TIME_IN_PAST`. Nothing about the source appointment changes.
- Neither refusal above is silently redirected to a different slot or a different time — the request fails outright, matching §8.5's existing gap-full refusal in spirit.
- A booking with **no** explicit time, appended beyond the placement map (§8.3.1) because every in-map position is claimed or elapsed, never publishes an Expected Time before the moment it is read. Assert this by reading the same Visit's `expected_time` at two different, later moments and confirming each is at-or-after the moment of that read.
- The floor above applies **only** to a key with no map slot (a beyond-map append, or a gap insertion created before this amendment). An ordinary in-map slot claim (routes b/c) still publishes its true nominal schedule time even when that time is earlier than "now" and the session has not been started — assert this does **not** get floored, so a not-yet-started session's queue still reads as its planned schedule rather than as a live clock.
- The floor never causes a `SessionQueueRecalculated` event to be suppressed for a genuine `Δ` change: two reads of the same floored key at the same real moment, taken before and after `accumulated_delay_seconds` increases, still differ once the increase pushes the rank-derived time past the floor.

### 21.15 Vacated-slot reuse for route (c) (§8.3, §11) — Proposed v7

*(New in v7 — proposed.)*
- A no-time-specified booking (route c, patient or staff) claims a vacated position — `cancelled`, `no_show`, or same-day-postponed-away source — when it is the earliest available candidate, ahead of any position past the map.
- The claiming booking receives the **identical `sort_key`** the vacated position held, and its own fresh `queue_number` and ordinary Expected Time.
- The vacated visit's own row — its `status`, `sort_key`, and `queue_number` — is **completely unchanged** after the new booking is created; assert this by re-reading the vacated row.
- Route (a) gap insertion and route (b) staff-directed-time claims are **not** affected — assert a gap insertion never lands on a vacated key, and a staff-directed time naming a vacated slot's clock time still routes exactly as before this amendment (or per §8.4a if drift applies).
- §7.7/§18 gating is unaffected: a Daily booking still cannot claim a vacated Advance-labelled or Daily-labelled slot before the Daily window opens, and capacity is evaluated under the session lock exactly as for any other route (c) booking.
- A `no_show` visit's attendee name becomes available for a fresh same-account, same-session booking (the named side effect of widening `is_live`, §4.1) — assert this explicitly, since it is a new, deliberate behavior change beyond the position-reuse itself.
- `v_sv_qn_uq` still prevents two live visits from sharing a `queue_number` — the vacated visit's old number is never reissued to anyone (§20.3 G5).

### 21.16 Schedule-drift proposal (§8.4a) — Proposed v7

*(New in v7 — proposed.)*
- A staff-directed booking whose literal requested time is already before `now` is refused outright with `REQUESTED_TIME_IN_PAST` — case 2, unchanged from v6.4.
- A staff-directed booking whose requested time is `>= now` but whose mapped position's delay-adjusted start has already passed returns a `proposed_alternative` and creates nothing — case 1.
- The same case-1/case-2 split applies identically to a same-day postponement's `target_time`/`shift_minutes`-derived time (`POSTPONE_TIME_IN_PAST` for case 2).
- A case-1 proposal is never created without a second, explicit confirmation naming the proposed alternative.
- On confirmation, the position is recomputed under the session lock; a proposal that has gone stale by the time of confirmation is not silently honoured.
- A gap-insertion request whose neighbour pair has drifted (§8.5) receives the same case-1 proposal treatment, not a hard refusal.
- §8.5 step 4's existing automatic later-shifting of neighbours for an exact staff-typed time between two claimed appointments is unaffected — add a scenario naming this explicitly, confirming no regression from this amendment.

### 21.9 Duplicate-attendee check (§4.1)
- One account may hold two active bookings in the same session for two different attendees.
- One account requesting a second booking for the **same** attendee (by normalized name) in the **same** session is rejected.
- The check does not consider other sessions, other dates, or bookings under other accounts, even for an identical name.
- `attendee_name = NULL` is compared against the account's own registered name, not treated as a wildcard exempt from the check.
- Fuzzy normalization catches whitespace variation, case variation in Latin text, Arabic diacritics, and common hamza/alif and word-final `ة`/`ه`, `ي`/`ى` variants — but does **not** match names that differ beyond these normalizations (no edit-distance or phonetic matching).

---

## 22. Change Log

| Version | Date | Change |
|---|---|---|
| **v7.4** | **2026-09-25** | **`requested_slot_time` shifts by the template-edit cascade's own `start_time` delta — narrow amendment to §12.2b and §6.3.2.** A directed-slot-claim or gap-inserted visit in a session the v7.3 cascade (below) touches has its stored `requested_slot_time` updated by `new_start_time − old_start_time`, in the same update pass and row lock that already writes the session's snapshot fields, preserving the original booking intent instead of leaving it pinned to the stale literal clock time or silently demoting the visit to forward-search placement. Scoped to exactly this one trigger — a strictly-future, in-scope template-edit cascade — and nowhere else; outside it, §12.2b's "never changes once set" still holds exactly as before. Expected Time is not separately recomputed: it falls out of the unchanged `ExpectedTimeResolver`/`ExpectedTimeCalculator` machinery once the stored input changes. A shift that would land at or beyond the new `end_time` routes the visit through the existing postponement mechanism instead of persisting an out-of-window value. A shifted visit's Expected Time change is subject to the same strictly-future-only earlier-movement check (§12.6's sole cascade exception) as every other appointment recalculated by this cascade — no separate allowance is introduced. Fixes a reported defect: a session whose `start_time` was pushed later by a template edit continued to display its directed/gap-inserted appointments (e.g. queue #1, booked at a literal time) at their stale pre-edit time, contradicting the cascade's own stated purpose. |
| **v7.3** | **2026-09-24** | **Template edits propagate to strictly future generated sessions only (§6.3.2, §12.6).** This explicitly supersedes the former blanket statement that a template edit never reaches an already-generated day, but only inside a narrow boundary: matching sessions by clinic, weekday, and template slot identity whose `session_date` is strictly later than today in the clinic's timezone. Today's session and all past sessions are excluded outright, regardless of whether today's session has started or has bookings. The propagated snapshot fields are `start_time`, `end_time`, `max_patients`, `advance_booking_quota`, and `consultation_duration_minutes`. Existing `visits.is_over_capacity` values remain immutable. Existing future appointments that still fit in the new session window receive recalculated Expected Time automatically; appointments whose original slot no longer exists go through the existing cancel-in-place/new-appointment postponement mechanism. This is also the sole exception to §12.6's never-earlier rule, and only for those strictly future sessions. No stored Expected Time or new placement mechanism is introduced. |
| **v7.2** | **2026-09-21** | **Requested-time delay isolation — approved and implemented (new §12.2b).** A directed slot claim (route b) or a gap insertion (route a)'s own `nominal_slot_time` at creation is now the literal requested clock time itself — snapped to the claimed position's grid for a directed claim, used as typed for a gap insertion — with **no `Δ` term added, ever, regardless of timing**. Fixes a real defect: a staff member typing a literal clock time into an already-delayed session previously saw it inflated by delay that predated their request (e.g. a `15:45` request could publish `20:00`). The cascade recurrence itself (`start(r) = max(nominal_slot_time(r), effective_finish(r-1))`, §12.2a) is untouched — it remains the only way delay reaches such an appointment after its creation, when a genuinely-overrunning predecessor is immediately ahead of it in the queue. `PostponementService::assertNotEarlier()` is deliberately left unchanged: a same-day postponement whose literal time computes earlier than the target's currently-published promise is still rejected outright (`POSTPONE_WOULD_MOVE_EARLIER`), which will now fire more often in a delayed session — expected, not a defect — and the staff-web postponement screen now surfaces the exact promised time from the rejection payload. **New `visits.requested_slot_time` column** (nullable, additive; §20.1 R12). **Decision A (approved, supersedes this entry's own companion document's former "out of scope" conclusion on Open Question 5/§9.1(a)):** while a session is unstarted, every appointment's published Expected Time now incorporates the session's *live*, growing pre-start delay — a deliberate reversal of the previously-tested "pinned at nominal until Start" behavior, delivered via a live flat-`Δ` substitution for ordinary ranks and a virtual rank-0 predecessor (`effective_finish(0) = plannedStart + live pre-start delay`) for directed/gap-inserted ranks, so the latter's own `nominal_slot_time` still never carries `Δ` directly. **Decision B (approved, resolves the companion document's Open Question 6):** two gap insertions in the same gap (up to 3, §8.5) requesting the same or near-identical literal time are no longer permitted to collide — the later one's own `requested_slot_time` is shifted, at creation time, to clear the earlier one by at least `D` (§12.7 rules 1/3), scoped to that one gap only. Full design and worked examples: `docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md` (companion document, now marked IMPLEMENTED). |
| **v7.1** | **2026-09-20** | **Session completion now also requires the planned end to have passed (§15, invariant 4, §21.7) — approved and implemented, not a draft.** Reverses one half of a previously deliberate, tested design point: a session whose appointments all finish before the planned end no longer completes immediately — it waits until the planned end arrives. The other half is unchanged: a session with outstanding work still never auto-closes, refuses bookings, or warns for running past its planned end. Completion is now three conditions, not two — the existing "at least one appointment" and "no non-terminal appointment" tests, plus `now >= session.end_time` — evaluated identically regardless of which of two triggers asks: the existing mutation-triggered re-check (inside the same transaction as the appointment write that makes the last one terminal, sufficient whenever the planned end has already passed by then) and a new periodic sweep, `sessions:complete-finished` (every minute, `open` sessions only, not `paused`), needed only for the case where every appointment is already terminal before the planned end arrives and nothing further touches the session to re-trigger the check. No schema change — `session.end_time` already exists and is compared in the clinic's timezone via the existing `SessionSchedule::plannedEndAt()`. `STAFF_API_DOCS.md` §7.5 updated to match. |
| **v7** | **2026-09-20** | **DRAFT — pending product-owner sign-off. Not yet approved.** Three behavioral amendments drafted for review, all clinic-stakeholder-requested: **(1) §8.3 "Available slot" widened for route (c) only** to include a position vacated by a `cancelled`, `no_show`, or same-day-postponed-away visit, at the identical `sort_key` — requires re-scoping `v_sv_sk_uq` to the existing `is_live` generated column (widened to also exclude `no_show`) rather than `is_active`; `v_sv_qn_uq` explicitly stays on `is_active` (new §20.3 G5) so a vacated visit never loses exclusive claim to its own `queue_number`. Named side effect: widening `is_live` also frees a `no_show` visit's attendee name for re-booking by the same account (§4.1). **(2) §12.2–§12.4's flat, session-wide delay scalar replaced by a new §12.2a per-rank cascading recurrence** — only the actual chain of affected appointments shifts, by exactly the overrun, and a naturally-slack later appointment absorbs delay and stops the cascade with no special-cased distance logic; a live in-progress overrun is now visible before completion, to the exact minute; pause/resume interruption is deliberately kept as a flat, global term (justified explicitly) rather than folded per-rank, so `accumulated_delay_seconds` is narrowed in meaning (no DDL change) rather than fully retired. **(3) New §8.4a** distinguishes a genuinely-elapsed requested time (still a hard `REQUESTED_TIME_IN_PAST`/`POSTPONE_TIME_IN_PAST` refusal) from schedule drift moving a named position's real slot later than its literal clock value (now a propose-then-explicit-confirm flow, never a silent substitution) — this also closes a confirmed pre-existing implementation defect where `PositionClaimService::claimAtRequestedTime()` already silently substituted a different slot in exactly the drift case. **No change proposed for the zero-Advance-appointments case** (§6.3) — confirmed already correctly implemented. New acceptance suites §21.15, §21.16, and additions to §21.4's monotonicity suite. Full implementation plan and open-questions list: `docs/SCHEDULING_V7_IMPLEMENTATION_PLAN.md`. This entry, and every "Proposed v7 — pending approval" annotation throughout this document, remain in force only once the product owner signs off; until then the v6.5 text they annotate is what governs. |
| **v6.5** | **2026-09-16** | **§7.1 amended — the Daily-window opening may be stated as a fixed clock time.** Additive: nothing in v6.4 changes meaning, and no other rule moves. Until now the employee's §7.1 choice could only be stored as `daily_booking_opens_minutes_before`, an offset from *that session's* planned start — which cannot express "the window opens at 08:00 every working day", because one stored offset lands at a different clock time on every day whose session starts at a different hour. §7.1 now records **two equivalent shapes** for the same choice, with `clinics.daily_booking_opens_at` + `daily_booking_opens_days_before` (`0` that morning, `1` the evening before) as the second, and states the precedence: **the clock time is the authority when set, the offset governs when it is `null`, and with neither set an enabled window still has no opening moment and is treated as not yet open.** The `null` default is what makes this change invisible to every clinic already configured. One additive, reversible migration on `clinics`; **§20.2's prohibitions are untouched** — nothing here stores a released-capacity marker, a position map, or an Expected Time. The boundary §2 uses to classify `advance` versus `daily`, and the value published as `daily_booking_opening_time`, both follow whichever shape governs. §7.2's closing triggers are unchanged. |
| v1 | 2026-08-22 | Initial specification. Approves *Deterministic Stable Weighted Distribution with Gap-Based Online Insertion*. Defines Daily Capacity as `C − A` measured at window-open, superseding the earlier `C − Q` derivation. Daily-window opening is clinic-configured (one day before or same day). Expected Time calculation, delay accumulation, and the never-earlier invariant documented in full. Booking cutoff dropped. Idempotency retained. No schema changes specified. |
| v2 | 2026-08-22 | **Queue-run boundary moved from Daily-window close to session start** (§7.3) — the Daily window's state no longer determines when numbers are assigned; it independently governs only when Daily bookings are accepted (§7.1–§7.2). **Two insertion mechanisms formally separated**: post-start Daily claims against the pre-computed distribution pattern (§8.4, no cap, bounded by Daily Capacity) versus staff-directed gap-based insertion (§8.5, capped at 3 per gap, 4th request rejected — supersedes the earlier "no cap" decision I1). §12.7 rewritten: Expected Time may never tie between two appointments (withdraws the earlier "may share" wording), must be sequential and duration-separated, and a recalculation may never silently reorder the queue. §14.2 revised: interruption duration is staff-specified, not automatically calculated, and applies exactly once. §6.3 distribution function given its full required-input list (`S`, `E`, `D`, `A`, `DC`, ratio), with `E` informational rather than spacing-driving, plus the one-Advance and zero-Advance special cases. §17 Idempotency-Key contract fully specified (header, scope, same/different-payload behavior, 24-hour retention). §7.2 midpoint confirmed to use planned, not actual, session duration. §5 patient-facing copy for an unassigned queue number specified exactly. Late-patient API visibility split: Staff API exposes `deferred`, Patient API exposes a safe equivalent. Queue-run execution model set to scheduled-primary, lazy-fallback-only. Remaining UNRESOLVED narrowed to the general-case distribution accumulator and the internal-key gap width; three further items reclassified from "unresolved policy question" to "persistence excluded from this pass by direction." No schema changes specified. |
| v3 | 2026-08-22 | **General-case accumulator approved (§6.3.1)** — a deterministic floor-difference formula (`floor(p×A/(A+DC))`), verified to produce exactly `A` Advance and `DC` Daily positions for any input, with a programmatically-checked worked example. **Internal-key gap width approved as a fixed 1000 (§8.2)**; the rebalance mechanism is withdrawn entirely — the fixed gap combined with the 3-per-gap cap makes it unnecessary by construction, not merely unlikely. **Staff-directed placement split into three routes (§8.3–§8.5)**: gap insertion (route a, only when the requested time falls between two already-claimed appointments, capped at 3 per gap) versus slot claim (routes b and c, onto any unclaimed pattern position — including an unfilled Advance-labelled one — uncapped, bounded only by Daily Capacity). Route (c), with no time given, and route (b) falling on an already-elapsed slot, both resolve via forward-only search to the first unclaimed slot at-or-after now, never producing a past Expected Time. A same-day-cancellation gap-fill is clarified to never reuse the cancelled visit's own internal key, since that key remains historically attached to the cancelled record. §20's two remaining blocking items are both resolved; only data-model persistence and one optional item remain. No schema changes specified. |
| **v6.4** | **2026-09-16** | **An explicit requested time already elapsed is refused outright; automatic placement beyond the map floors at now (§8.3.1, §8.4, §8.5).** Found by manual testing, not by the specification anticipating it: three routes could each publish an Expected Time before the current moment. §8.3.1's `max(C, highest claimed) + 1` computes a *position*, but §12.1a's rank basis — the only basis a beyond-map key has, by design — carries no reference to "now" at all, so a small or heavily-populated map could append a walk-in at a rank whose time had already passed, even though the position arithmetic looked fine. §8.5's gap insertion never compared its neighbours' Expected Times to "now" either, so a staff-directed insertion — or, via `PostponementService` reusing the identical mechanism, a same-day postponement's `target_time` or `shift_minutes` — could squeeze between two already-elapsed neighbours and publish a time in the past. **Resolved two ways, not one, because the two situations differ in who is answerable for the result:** (1) An **explicit** time the caller named — a manual booking's `requested_time`, or a same-day postponement's `target_time`/`shift_minutes` — that has already elapsed **is now refused outright** (`REQUESTED_TIME_IN_PAST`, `POSTPONE_TIME_IN_PAST`) rather than silently redirected to a different slot the caller did not ask for. This **supersedes §8.4's route-(b) corollary** as previously written ("falls back to route (c) instead"): that silent substitution is withdrawn for every route, not only route (b), because it always meant confirming an outcome the caller never saw. (2) **Automatic** placement with no explicit time still honours §9's "must be accepted" guarantee, but a key with no map slot — a beyond-map append (§8.3.1) or a gap insertion (§8.5) — has its rank-derived Expected Time **floored at the current moment on every read**, never at write time and never stored (§20.2 F5 stands: `max(rank_time, now)` is computed exactly where `max(slot_time, rank_time) + Δ` already was, in `ExpectedTimeResolver`). **§12.6 is unaffected and still structural**: `now` only advances, so flooring at it cannot make a non-decreasing sequence decrease. **The floor is deliberately not applied to an ordinary in-map slot claim** (§8.4 routes b/c): that appointment must keep publishing its true nominal schedule time even before the session is started, exactly as §21.10 already requires, and the client combines it with the session's separately-exposed `is_started`/`delay_minutes` — flooring it at "now" would hide that a session is running late rather than reveal it, and would also mask a genuine `Δ` change from the realtime queue-shift diff, which depends on this value moving only when the schedule itself actually does. New acceptance suite §21.14. No schema change; no new domain storage. |
| **v6.1** | **2026-08-26** | **New §8.3.1, Append beyond the map — approved.** An additive amendment, not a revision: nothing in v6 changes meaning. §8.3's three routes describe where a booking lands *within* the placement map, and the map holds exactly `C` positions at fixed times — so two ordinary staff situations had no route at all: an over-capacity addition when every position is claimed (§18.4), and a walk-in arriving after every remaining position has elapsed (§9, §15). Both are situations the specification already requires to be **accepted**, leaving an unstated gap between "must be accepted" and "has nowhere to go". Resolved by appending after the last position — `max(C, highest claimed) + 1`, the canonical `position × 1000` internal key (§8.2), and a **`queue_number` assigned immediately** as for any slot claim (§5), since an appended booking sits after every numbered position rather than between two of them and so is not §8.5's unnumbered case. **Staff only** — a patient booking that exhausts the map is still refused outright (§18.4), and no client flag reaches this path. Uncapped, like §8.4 and unlike §8.5. **No existing appointment is moved, renumbered, or re-keyed**, so §13 is untouched by construction. Placement only: whether an over-capacity booking may exist is still settled by §18.4's warn-then-confirm, and the Visit is stamped per §18.3 as anywhere else. §8.3's routing list gains step 3. |
| **v6.3** | **2026-09-13** | **New §12.1a — Expected Time is the later of the slot and the rank.** A reconciliation the specification always needed but never stated: §12.1 anchors the time on the claimed **position**, while §12.5 requires an insertion ahead of a patient to push that patient **later**, which only the **rank** can express — and a gap insertion (§8.5) owns no position at all. Implementation had resolved this by using rank alone, which understated any booking whose position sat further ahead than the queue had filled: an appointment holding the 12:00 slot with four people booked was published as 10:00. Worse, §12.2 measures slip against the same value, so that patient — seen at 12:00 and finished at 12:15, exactly on time — recorded **120 minutes** of delay, which `Δ` then never gave back (§12.3). The published time is now `max(slot_time, rank_time) + Δ`, with the slot basis skipped for a key that owns no position: a gap insertion, or a position past `C` (§8.3.1), both of which correctly fall back to rank. **§12.6 is unaffected and still structural** — both terms are non-decreasing for a fixed booking, so their maximum is too; no stored published time is introduced and §20.2 F5 stands. Visible effect: Advance Expected Times now spread across the session as §12.1 always said they would, rather than packing at its start. No other rule changes. |
| **v6.2** | **2026-09-12** | **Same-day postponement unblocked; one numbering rule for both cases (§11a.1, §21.12).** v6's rule that a same-day postponement leaves `queue_number` **unchanged** is **withdrawn** — implementation showed it cannot be honoured. A postponement must leave the patient's old position occupied, or every appointment between the old and new position is pulled **earlier**, which §11a.4 forbids and which §12.4 warns of in terms: Expected Time is derived from ordinal rank, and the never-earlier rule holds structurally *only* while positions never move. The vacated row therefore survives as a cancelled placeholder holding its internal key — and it must keep its own number, because §11 has a cancelled appointment reserve its number so nobody reuses it. Two live rows cannot hold one number, so the patient receives a **new** one. **Both cases now read the same way: a postponed patient always receives a new `queue_number`, and no other patient is ever renumbered or re-keyed.** Invariant 5 is unaffected: it forbids a *silent* replacement, and postponement is explicit and staff-confirmed (§11a.4). The alternative — storing each patient's published Expected Time, which §12.4 says a movable position would require — was rejected because §20.2 F5 forbids it. No change to §12, §13, §18, or to any other rule; **no new domain storage** (one generated column was added to `visits` purely so the duplicate-attendee unique index stops counting cancelled rows, which also fixes an unrelated defect where cancelling and re-booking in one session failed outright). |
| **v6** | **2026-08-25** | **Both remaining open items resolved; this specification now has no UNRESOLVED entry.** **Postponement approved (new §11a)** — previously the one blocking open question. Same-day or different-day. A postponed patient receives a new internal ordering key routed through the *existing* placement mechanisms with no new machinery: a new position falling between two already-claimed appointments is a gap insertion and **is** subject to the 3-per-gap cap, while a position mapping to an unclaimed slot is an uncapped slot claim. **No other patient is renumbered.** The patient's own `queue_number` is **unchanged** for a same-day postponement — which is what keeps invariant 5 intact, since nothing already shown to a patient is replaced — and is assigned by the **target session's** normal rules for a different-day postponement. **Group postponement** selects by time range and either shifts the group later in place, preserving relative order and changing no number, or cancels it in the source session and re-books it in the target subject to that session's capacity, channel, and placement rules. Three **hard rejections**: moving anyone earlier than an already-published Expected Time, postponing from a `completed` or `cancelled` session, and postponing a `completed` or `no_show` appointment. **Explicit staff confirmation** is required, in the shape of §18.4's over-capacity confirmation; **no actor is recorded** (§19). Postponement requires **no new storage** — `session_adjustments` already carries `postpone_selected` / `postpone_day`, and `adjustment_affected_visits` already carries `new_queue_number` and `new_session_visit_id`, which map onto the two cases exactly. **Over-capacity warning history approved as NOT stored (new §18.5)** — no log and no warnings table; `visits.is_over_capacity` and the derived `over_capacity_count` remain the only record, and a log would be a third representation of one fact. Because a patient booking over capacity is refused outright, every `true` flag is already a staff-confirmed override, so the flag identifies the override without a separate warning record. Added as §20.2 F8. **§20.4 rewritten from "Remaining UNRESOLVED" to "UNRESOLVED — none."** §19 extended to cover postponement and warning history. New acceptance suites §21.12 (postponement) and §21.13 (warning history); postponement folded into the §21.4 monotonicity property test rather than tested in isolation. **Total Appointment Capacity is now mandatory** (§20.3 G4): `max_patients` is `NOT NULL` with a default of 60 on both `schedule_templates` and `session_visits`. The unlimited session is removed rather than special-cased, because §6.3.2 defines the placement map as `distribute(Q, C − Q)` and so had no map for one — meaning such a session could never have taken a booking. The `IS NULL` branches of §18.2 and §18.3 are withdrawn accordingly; both comparisons now always have their operands. |
| **v5** | **2026-08-25** | **Breaking revision — two mechanisms removed outright.** **(1) The queue run no longer exists.** `queue_number` is assigned at **booking creation** wherever a numbered position can be claimed (§4, §5); §7.3 (queue-run boundary) and §7.5 (scheduled-primary / lazy-fallback execution) are deleted and retained only as tombstones; §5's three-state lifecycle becomes two states, losing "Assigned at queue run"; the approved patient-facing copy changes to *"Queue number will be assigned when you are called."* **(2) Session start becomes an explicit staff action (§7.6)** — rejected before the Planned Start, recording `actual_started_at`, idempotent as a state transition so a repeat Start returns the existing state even without an `Idempotency-Key` and never rewrites the timestamp, with **no actor recorded** (`started_by_staff_id` is forbidden, §20 F3). **New §6.3.2, the Placement Map** — anchored on `distribute(Q, C−Q)` so the pattern is stable across arrivals rather than shifting with the live Advance count, which would have renumbered patients; the map is explicitly a *placement* device that **reserves no capacity**, and the hard-reservation-then-release design considered during this revision is recorded as **withdrawn** (§20 F4). **New §7.7**, patient session selection and channel determination, making explicit that a patient may **never** create a Daily booking before the window opens (invariant 16) while staff, governed by the same channel rule, are not subject to that gate and are never automatically Daily. **New §12.3a, Pre-Start Delay** — `floor(elapsed/5)×5` while unstarted, derived on read, frozen at the last displayed step on Start (`09:00` planned, `09:07` start → `Δ = 5`, not 7); the exact-elapsed and reset-to-zero alternatives are recorded as rejected. **§18.3 sharpened**: `visits.is_over_capacity` is now defined exactly as an immutable creation-time snapshot (`active including this new visit > capacity`, strict `>`, `false` when capacity is unconfigured), never recalculated; **§18.2 emphasises that `over_capacity_count` is live-derived and never persisted**; the **session-level over-capacity boolean is removed** so the concept exists exactly once (§20 F2). **§18.4 splits staff from patients**: staff are warned with both current and resulting figures and proceed only on explicit confirmation, patients are refused outright with no Visit created and no override available. **§12.4** records that no `published_expected_time` column is needed because monotonicity is structural, and **§12.1** freezes `D` per session to close the one input that could otherwise shrink. **§17** extends idempotency to session start and approves the session-row-lock concurrency rule. **§19's blanket "all database-schema changes excluded" is lifted**; **§20 is rewritten** from "Open Questions — UNRESOLVED" into **Data-Model Requirements**, closing all four v4 persistence items and adding an explicit **forbidden** list (F1–F7) and governance constraints (G1–G3). Three new invariants (15–17). New acceptance suites §21.10 (session start) and §21.11 (pre-start delay); §21.1, §21.2, §21.3, §21.6, and §21.8 substantially extended. |
| v4 | 2026-08-22 | **New duplicate-attendee check (§4.1)**: an account may hold multiple active bookings in the same session only for distinct attendees, checked by fuzzy-normalized name comparison scoped to that session; `NULL` (self) compares against the account's registered name. Flags a known, named conflict with the existing `visits` unique constraint (`v_sv_cp_uq`), which independently blocks this today — the schema change is deferred, not silently resolved. **§14.2 revised a second time**: the interruption duration is now computed automatically as `resumed_at − paused_at`, reversing the v2 decision that required manual staff entry — this is a direct measurement of two already-deliberate staff actions (pause, resume), not an estimate, and is kept independent of the general §12.2 slip-detection mechanism so the same delay is never counted twice. §20's persistence list updated accordingly; a new schema item added for the attendee-check constraint change. No schema changes made in this pass — both remain documented as required, deferred data-model work. |

# MedLink — Scheduling Algorithm Specification

**Status:** Approved rules through v14 (2026-10-06) — a System Admin may delete an appointment of a live queue as a data removal, the one bounded exception to the never-earlier rule (§11b, §12.6, §13, §8.5, §21.23) — building on v12 (2026-10-06) — a staff booking may choose a place from the offered list (§8.3 route (c′), §8.4, §9, §17, §21.21) — building on v11 (2026-10-05) — "Examine now" out of turn releases the patient's place, the room-busy floor and confirmed session activation (§7.6, §8.3.2, §10, §12.2a, §21.20) — building on v10 (2026-10-05) — typed times are located among the published appointments (§8.3, §8.4a, §8.5, §21.19) — on v9 (2026-10-05) — promised times and the start floor (§12.3a, §12.2b, §21.18) — and on v8.1 and v8 (2026-10-05) — vacated places (§8.3.2, §12.2a, §21.17) — and on v7.5 (2026-10-03). The v7 redline that earlier revisions carried as "pending approval" is **approved and implemented as of v7.5**, together with the placement, confirmation, start-anchor, Advance-window and staff Advance-quota rules of §7.7, §8.4a and §8.5. This document and the code describe the same behaviour. **No UNRESOLVED item remains (§20.4).** **Version:** v11 — 2026-10-05, approved ("Examine now" out of turn releases the patient's place, with the room-busy floor in Expected Time, and a confirmed session activation — §10, §12.2a, §7.6), on top of v10 — 2026-10-05, approved (typed times are located among the published appointments — §8.3), on top of v9 — 2026-10-05, approved (promised times and the start floor — §12.3a), on top of v8.1 and v8 — 2026-10-05, approved (vacated places: a cancelled, no-show or postponed-away appointment becomes a record only and its place is reused — §8.3.2; v8.1 stays in force), on top of v6.5 — 2026-09-16, plus **v7.1 — 2026-09-20, approved and implemented** (session-completion timing, §15), plus **v7.2 — 2026-09-21, approved and implemented** (requested-time delay isolation, §12.2b), with the **v7 redline approved by v7.5** (§22). *(v7.2 note, corrected here as a non-behavioral documentation fix: §12.2a's own "Approved v7.5" heading has lagged the actual codebase since the v7.1 entry above — `ExpectedTimeCalculator::cascadingStartTimes()` is already the sole production entry point `ExpectedTimeResolver` calls, superseding the pre-v7 `forKey()` flat model in the running system. §12.2a's cascading recurrence, and the vacated-slot-reuse and schedule-drift amendments alongside it, are treated as approved and implemented for the purposes of this v7.2 entry, which builds directly on the recurrence; the heading itself is left as a separate, tracked cleanup rather than rewritten wholesale here, to keep this pass's diff to what v7.2 actually changes.)* *(v7 note: the header previously read "v6.4" although §22's own top row was already v6.5 — corrected here as a non-behavioral fix; see the v7 change-log entry.)*
**Approved algorithm:** Deterministic Stable Weighted Distribution with Booking-Time Numbering and Gap-Based Online Insertion

This is the specification whose absence previously blocked all queue, distribution, and Expected-Time work under Booking Policy §20 and `CLAUDE.md` §7. Those blocks are lifted for every rule stated here as approved.

**Scope of this pass:** documentation only. No production code is written and no migration is created. **Unlike v1–v4, this version does specify the database changes it requires** — the "schema work excluded by direction" constraint that governed the earlier versions is lifted (§19, §20). Items still genuinely undecided are marked **UNRESOLVED** and must not be implemented until approved.

> **v5 is a breaking revision.** Two mechanisms present in v1–v4 are **removed outright**, not deprecated:
>
> 1. **The queue run no longer exists.** Queue numbers are assigned at **booking creation**, not at session start (§4, §5). Everything that described a one-time numbering event at session start is deleted.
> 2. **Session start is an explicit staff action**, never a clock event and never a scheduled process (§7.6). The scheduled-primary / lazy-fallback execution model of v2 is withdrawn.
>
> Neither mechanism was ever implemented, so this is a documentation correction rather than a migration of live behavior. Sections carrying the old rules are marked **REMOVED IN v5** rather than silently deleted, so a reader of an older copy can find what happened to them.

> **v14 (2026-10-06) — admin deletion of an appointment.** *(Amendment 2026-10-06, v14; v13 is reserved by the patient-booking-stop proposal and is not yet written here.)* A System Admin can now delete appointments, clinics, doctors, specializations, staff accounts and working-hour entries from the admin panel, behind a typed confirmation, either recoverably (soft delete) or permanently. Deleting a clinic or doctor removes everything that belongs to it, so the queue disappears with it and no rule is involved. Deleting a single appointment is different, and v14 states exactly how (§11b):
>
> 1. **An appointment of a finished session** (`completed` / `cancelled`) is plain data. Removing it changes nothing anyone is waiting on.
> 2. **An appointment of a live session** (`open` / `paused`) holds a place in the queue, and an administrative deletion **removes the place** — it is a data removal, not a cancellation (§11 keeps the row as a vacated place; §11b does not). A canonical position becomes an unclaimed map position again, a gap-insertion key ceases to exist, nobody is renumbered or re-keyed, and the **derived** Expected Time of those behind it is recomputed on the next read and **may be earlier** than the time they were shown. This is the **one bounded exception** to §12.6 and §13, available to the administrator alone, announced to the clients through the existing queue-recalculated event, and never a side effect of any other event.
> 3. **The patient in the room** (`in_progress`) is never deleted by this action.
> 4. **The 3-per-gap cap (§8.5)** counts the keys that exist, so a deleted insertion key no longer counts. Capacity is recomputed from what remains; `visits.is_over_capacity` of every other appointment is untouched (G2).
>
> **Unchanged:** cancellation, no-show and postponement (§11, §11a), every other patient's number, key and `requested_slot_time`, `accumulated_delay_seconds`, idempotency and the session row lock (§17), and the rule that no Expected Time is stored (§20.2 F5). **No schema change** and no data migration. The tooling — `App\Services\Deletion\*` and the admin panel actions — is described in `docs/ADMIN_DELETION_PLAN.md`.

> **v12 (2026-10-06) — a staff booking may choose a place from the offered list.** *(Amendment 2026-10-06, v12.)* Until v12 a clinic employee adding a patient had two ways to say where: leave the time empty — the server then took the first free place, invisibly (route (c)) — or type a clock time (§8.3, v10). v12 lets the employee **see the times a booking could take and choose one**:
>
> 1. **The offered list (§8.3, §8.4).** A read-only list of times, derived — never stored, never reserved (§20.2): the **first empty slot** (the first position nobody has booked), **every vacated place** still ahead (§8.3.2, including a place released by an out-of-turn examination) and the **end of the queue** (the first place after the last one claimed, or the extra appointment of §8.3.1). It is cut from the same predicate the forward search uses, so a listed time can be booked and the list cannot disagree with the booking. Each entry is a key and a time — the screen says nothing about *why* a time is offered. The time is the Expected Time the appointment would then be published at (§12.2a); like every Expected Time it can only move later (§12.6).
> 2. **Route (c′) — a place chosen from the list (§8.3, §8.4).** The booking names the place by its internal key. It is not a new placement mechanism: it is route (c) with the employee choosing among the candidates instead of taking the first. **Under the session lock** the place must still be one the search would consider; otherwise the booking is refused (`SLOT_NO_LONGER_AVAILABLE`) and nothing is created. A snapshot list is advisory: another booking or the clock can overtake it, and that is settled at the only moment that matters.
> 3. **Which places qualify (§6.1, §8.4).** On a **future day** a booking that will be Advance is offered only the places an Advance booking may take (Advance spreading, §6.3.2, invariant 11, is unchanged — the override is still the typed time, route (b)). On **the current day every remaining place is a Daily place** (unused Advance allocation flows to Daily use, §6.1) and all of them are offered, whatever their map label. **The booking's own classification is never changed by the list** (§7.7, invariant 3): a staff booking made today before the Daily window has opened is still `advance`.
> 4. **Confirmations (§8.4a).** There is no typed time to differ from, so `placed_after_overlap` and `moved_to_next_available` do not arise. The staff Advance-quota, over-capacity and `outside_advance_window` confirmations apply as before, and **an extra appointment past the last position keeps its `extra_appointment_on_duty` confirmation**, because the list shows only times.
>
> **Unchanged:** typed times (§8.3 v10, §8.4a), the automatic placement when nothing is chosen, numbering (a vacated canonical place hands over its own number; a vacated insertion place stays unnumbered and uses no cap), the 3-per-gap cap (§8.5), capacity and the immutable `is_over_capacity` (§18), the never-earlier and no-pull-forward rules (§12.6, §13), `requested_slot_time` (§12.2b), postponement (§11a), patient booking, the session row lock and idempotency (§17). **No schema change and no stored state** (§20.1, §20.2). Sections carrying the added wording are marked "Amended 2026-10-06, v12".

> **v11 (2026-10-05) — "Examine now" out of turn, confirmed session activation, and the intake controls.** *(Amendment 2026-10-05, v11.)* Before v11, "Consult this patient now" (§10) was **status-only** for every patient. A patient examined ahead of others who were still waiting kept their number and their place, so the queue went on counting them as one of the waiting; the delay their consultation caused reached the patients behind only when it finally completed (§12.5, "No double-counting"); and on a session that had not been started, or was paused, the employee first had to Start or Resume — which admitted the first waiting patient, not the one the employee had chosen. v11 changes two rules and records one non-change:
>
> 1. **A patient examined out of turn releases their place, and the room is held (§10, §8.3.2, §12.2a).** "Out of turn" means that at least one other appointment still waiting (`booked`, `deferred` or legacy `called`) has a smaller internal ordering key — judged on the key alone, never on `queue_number` or Expected Time (§12.7). Such a patient stays the **same appointment** (same row, same history) and becomes the current patient, but their **place is released**: it becomes a vacated place (§8.3.2), they **give up their `queue_number`** for good (it goes to the place's next occupant) and they publish **no Expected Time**. A patient who is simply next — nobody waiting sits ahead, a late (`deferred`) patient who is first in line included — keeps number and place exactly as before. Because the patient in the room occupies the doctor but **no rank**, the cascade carries a derived **room-busy floor** (§12.2a): the appointments whose slot the consultation overlaps, and the consecutive ranks behind them, are pushed later **at once**, not only at the next completion. Nothing is pulled earlier, nobody else is renumbered or re-keyed, and a released patient **cannot go back to waiting**. Capacity is untouched: releasing a place does not free a seat (§18).
> 2. **Starting or resuming the session may be confirmed inside "Examine now" (§7.6, §14.2).** If the session is not running when the employee presses "Examine now", the server asks for a confirmation instead of failing with a hint; once confirmed, the same request starts the session (or resumes it) **without admitting the first waiting patient** — the patient the employee named is the one who goes in. Start stays an explicit human action, is still refused before the planned start, still records no actor and is still idempotent; the plain Start and Resume actions are unchanged.
> 3. **The intake controls are not a rule change.** The staff home page now offers Pause and Resume of intake above the current-patient card. They call the pause and resume actions that already existed (§14.2) — pausing blocks all new bookings, patient and staff, and the interruption is added to the delay once, at resume; resuming admits the next waiting patient if the room is free, as before. No scheduling rule moves.
>
> **Unchanged:** placement and booking (§8.3–§8.5), capacity and the immutable `is_over_capacity` (§18), every other patient's number and key, the never-earlier rule (§12.6, §13), idempotency and the session row lock (§17), the plain Start and Resume actions. **Schema (§20.1 R16):** one nullable column, `visits.place_released_at`, and a generated column `visits.holds_place` on which the unique index `v_sv_sk_uq` is re-scoped so the next occupant of a released place can share its internal key; nothing is backfilled. **No Expected Time and no session-level flag is stored** (§20.2 F5, F2). Sections carrying the superseded wording are marked "Superseded by v11" or "Amended 2026-10-05, v11".

> **v10 (2026-10-05) — typed times are located among the published appointments.** *(Amendment 2026-10-05, v10.)* Before v10, a clock time typed by staff was mapped onto the planned grid on the delay-adjusted timeline (`S + (p − 1) × D + Δ`, §8.4a) to a *position*; if that position was already claimed, the booking became a gap insertion **after** its occupant. The times shown on screen come from the cascade (§12.2a) and routinely differ from the grid — a queue pushed by an overrunning patient, promised times, the start floor — so a time that looked free on screen could map to a claimed position: the booking became an unnumbered insertion placed behind an appointment and was published far later than typed (a real case: typed 03:30, published 03:50). v10:
>
> 1. **The typed time is located among the appointments as published** (§8.3): every rank — live appointment or vacated place — holds a window `[published start, effective finish)`, half-open. Inside a **vacated place's** window the booking takes that place; inside a **live appointment's** window it goes **right after it, never in front** (after confirmation, adjustment `placed_after_overlap`); in **free time** it goes between the two ranks as typed, with no confirmation.
> 2. **An unclaimed map position lying strictly between the two neighbours is claimed first** (route b); only when there is none is the booking an **insertion** (route a: midpoint key, 3-per-gap cap unchanged).
> 3. **Decision B (same-gap spacing at creation, §12.2b) is withdrawn.** The cascade already separates consecutive ranks by `D` (§12.7), and an insertion's `requested_slot_time` is always exactly the time typed. The adjustment `gap_collision_shift` no longer exists.
>
> A booking with no typed time (forward search, v8.1, the promised times of v9), the start-anchor and past-time refusals, numbering, the invariants (nothing moves earlier, nobody else is renumbered), capacity, idempotency and the template-cascade shift of `requested_slot_time` are unchanged. **No schema change and no data migration** (§20.1 R15). The grid mapping (`SessionPlacement::positionAt`) is removed.

> **v9 (2026-10-05) — promised times and the start floor.** *(Amendment 2026-10-05, v9.)* Before v9, the delay a session accrued while its doctor had not started (§12.3a) was added **flat** to every appointment's Expected Time, so an appointment shown at 02:35 slid to 02:45 at 02:26 although its time had not come, and at Start the frozen delay was added flat to everyone. v9 changes two things and nothing else:
>
> 1. **A booking keeps the time it was promised.** A no-time (route c) placement made while the session carries delay `Δ > 0` shows `slot nominal + Δ`, and that time is **stored** as the visit's `requested_slot_time` and treated exactly like a typed time (§12.2b: a baseline with no `Δ` term added). A booking made with no delay running stores nothing and stays derived from its slot.
> 2. **The start delay is a floor, not a flat term.** It is the finish of a **virtual predecessor** (`effective_finish(0) = S + startFloor`): the first appointment cannot begin before it, and the §12.2a cascade carries lateness to whoever it overlaps and no further. An appointment whose own time is still ahead keeps it until the clock reaches it. **Only interruptions (§14.2) stay flat.**
>
> Typed-time mapping (§8.4a; *superseded by v10 above*), the forward-search test of v8.1, session start (§7.6), capacity, channels, numbering, vacated places, the 3-per-gap cap and the never-earlier rule are unchanged; no stored appointment is migrated (§20.1 R14). Sections carrying the superseded wording are marked "Superseded by v9".

> **v8 (2026-10-05) — vacated places.** A position whose appointment was cancelled, became a no-show or was postponed away is a **vacated place**. v8 changes what that leaves behind:
>
> 1. The vacated appointment becomes **a record only**: it keeps its row, status, internal key and `requested_slot_time` but **gives up its `queue_number`**. The number returns to the place and goes to whoever next occupies it. No other patient is renumbered.
> 2. The place **still reserves one consultation duration `D`** in the Expected-Time cascade until someone occupies it, so nobody behind it moves earlier (§12.6, §13 are unchanged).
> 3. The cascade ranks **places, not rows** (§12.2a): several rows on one internal key are one rank, which fixes an over-count that silently consumed "ghost" time after a place had been reused.
> 4. A no-time booking takes the **first empty place** (§8.3.2). A vacated gap-insertion place is reusable by staff only and stays unnumbered.
>
> Sections carrying the superseded v7.5 wording (the "fresh number" correction in §8.3, "keeps its number" in §11, §11a.1, §20.3 G5 and §21) are rewritten and marked "Amended 2026-10-05, v8".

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
| **Actual Start** | The moment a clinic employee explicitly confirmed the doctor began examining patients (§7.6). Recorded as `actual_started_at`. Never inferred from the clock, never set by a scheduled process. *(Amended 2026-10-05, v11: the Start action, or the employee's confirmation of the activation offered by "Examine now" — §7.6; in both it is an explicit staff decision.)* |
| **Pre-Start Delay** | The delay accruing while the Planned Start has passed but the session has not been started, in five-minute floor steps (§12.3a). Since v9 it acts as a **start floor** for the first appointment, not as a flat delay on every appointment. |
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
| **Vacated place** | *(v8.)* A position (internal key) in a session whose appointment was `cancelled`, became `no_show`, or was postponed away, and which no live appointment currently occupies. The appointment row remains as a record only and holds no `queue_number`; the place still reserves one `D` in the Expected-Time cascade until it is occupied (§8.3.2, §12.2a). |
| **Out of turn / released place** | *(v11.)* A patient is examined **out of turn** when at least one other appointment still waiting (`booked`, `deferred` or legacy `called`) has a smaller internal ordering key. Their place is then **released**: `visits.place_released_at` is set, `queue_number` becomes NULL, `sort_key` stays as the memory of the place, and the place is from then on a vacated place (§8.3.2 item 12). The patient stays the same appointment row, `in_progress` and then `completed`. A patient examined **in turn** — nobody waiting sits ahead — keeps number and place (§10). |
| **Room-busy floor** (`roomBusyUntil`) | *(v11.)* A derived moment, never stored, before which no appointment with a waiting or in-room patient can start, because the doctor is held by a consultation that occupies no rank — a patient examined out of turn (§12.2a). |
| **Expected Time** | Derived, recalculable estimate of when a patient will be seen. Never a source of truth for anything. |
| **Average consultation duration** (`D`) | The clinic-configured average length of one consultation, snapshotted onto the session at materialization (§12.1). |
| **Operational delay** (`Δ`) | Accumulated lateness of the running session relative to its assumed schedule. Monotonically non-decreasing. |

**REMOVED IN v5 — "Queue run."** v1–v4 defined a *queue run*: "the single, one-time event, triggered by session start, that assigns queue numbers for the bookings collected by that moment." **This concept no longer exists.** Numbers are assigned at booking creation (§4, §5). There is no scheduled queue run, no lazy queue run, and no numbering event at session start. Any document, comment, or test still referring to a queue run is stale.

**The four values, never to be conflated.** This distinction is the backbone of the design and is restated formally in §8.1 and §12.7.

| Value | Assigned | Mutable? | Ordering authority? |
|---|---|---|---|
| **Position** | At booking creation | No | No — it is an input to the internal key |
| **`queue_number`** | At booking creation when a numbered position is claimed; otherwise at call time | **Never**, once exposed *(Amended 2026-10-05, v8 and v11: it is released only when its own appointment is vacated or examined out of turn — §5)* | **Never** |
| **Internal ordering key** (`sort_key`) | At booking creation, always | Only for the inserted booking itself | **Yes — the sole authority** |
| **Expected Time** | Derived on read | Recomputed; may only move later | **Never** |

---

## 3. Authoritative Business Invariants

These hold without exception. Any implementation that violates one is wrong regardless of how reasonable it looks.

1. **One unified queue per session.** No separate Advance and Daily queues.
2. **`booking_channel` never determines order.** It is classification and reporting only.
3. **Booking origin and booking channel are independent.** Neither may be inferred from the other.
4. **The planned session end is not a deadline — for running long.** A session with outstanding work runs until its appointments are done, however far past the planned end that takes, and no warning is required for passing it. *(Amended 2026-09-20 — early completion now additionally requires the planned end to have passed; see §15.)*
5. **`queue_number` is assigned at booking creation** wherever a numbered position can be claimed, and is **stable once assigned**. No later booking, insertion, cancellation, delay, or override may renumber it or anyone ahead of it. *(Amended in v5 — supersedes "assigned at the queue run.")* *(Amended 2026-10-05, v8: the one thing that releases a number is the appointment itself being vacated — cancelled, no-show or postponed away. It then gives its number back to the place (§8.3.2). No **other** patient's number is ever changed.)* *(Amended 2026-10-05, v11 — "the one thing" above is now one of **three**: a number is also released when its appointment is **examined out of turn** (§10, §8.3.2 item 12). The patient in the room gives the number up and publishes none, so a patient is still never shown a number that is later replaced. No other patient's number is changed.)*
6. **Expected Time is derived, never authoritative.** It is not a source of truth for ordering, and neither is `appointment_time`.
7. **Expected Time never moves earlier.** It may stay the same or move later. Nothing pulls an appointment forward.
8. **Cancellation and no-show never advance anyone automatically.**
9. **A capacity override is explicit and authorized.** Never inferred from a client-supplied flag. Available to staff only; patients have no override (§18.4).
10. **The queue-number sequence may contain gaps.** *(Amended 2026-10-05, v8 — previously "A cancelled patient keeps their number.")* A vacated appointment (cancelled, no-show, postponed away) **loses its number**; the place's number goes to whoever next occupies the place, and until then the sequence has a gap. Cancellation is still a status change, not a deletion — the row remains as a record. *(Amended 2026-10-05, v11: the same holds for a place **released** by a patient examined out of turn — the number returns to the place, the patient in the room has none, and until the place is reoccupied the sequence has a gap.)*
11. **Advance bookings are spread across the session**, never given the first N consecutive positions.
12. **An insertion never disturbs anyone already placed.**
13. **At most 3 gap insertions may sit between the same two originally-adjacent appointments.** A 4th is rejected with a clear error. *(Amended 2026-08-22 — supersedes the earlier "no cap on insertions" decision. This cap governs gap insertion only — route (a) of §8.3 — and never a slot claim onto an unclaimed position; see §8.4, §8.5.)*
14. **Booking creation is race-safe and idempotent.**
15. **Actual start is an explicit human action, never a clock event.** *(New in v5.)* Reaching the Planned Start starts nothing. Only a clinic employee's Start action begins examinations (§7.6), and it is rejected before the Planned Start. *(Amended 2026-10-05, v11: the employee's explicit confirmation of the activation offered by "Examine now" also starts — or resumes — the session, admitting only the patient named, and is refused before the Planned Start exactly like Start; §7.6.)*
16. **A patient may not create a Daily booking before the Daily window opens.** *(New in v5.)* Unused Daily capacity is never reserved or held on a patient's behalf, and no Daily booking opportunity is exposed before the window opens (§7.1, §7.7).
17. **Over-capacity is two distinct facts, never one.** *(New in v5.)* The per-booking flag is an immutable snapshot taken at creation; the session's over-capacity count is a live derived value that is never persisted (§18.2, §18.3).
18. **A staff-typed clock time is honoured exactly, and nothing that differs from it is applied silently.** *(New in v7.5.)* The time is kept as typed and **located among the appointments as published** (§8.3; *amended 2026-10-05, v10 — it is no longer mapped onto the delay-adjusted grid*). When the placement would differ — no position at that time, an extra appointment, a typed time inside a live appointment's window (`placed_after_overlap`), an Advance booking past the planned end — the employee is told exactly what will happen and the booking is created only after an explicit confirmation (§8.4a).
19. **Advance appointments start inside the planned duty.** *(New in v7.5.)* A patient's Advance booking never takes a position that starts at or after the planned end. Staff may place one only after an explicit confirmation. Daily appointments are not limited by the planned window (§7.7).
20. **A vacated place reserves its consultation time until someone occupies it.** *(New in v8.)* The place stays part of the queue and still consumes one `D` in the Expected-Time cascade, so nobody behind it moves earlier. Reusing it changes no other appointment's time, number or key (§8.3.2, §12.2a). *(Amended 2026-10-05, v11: a place **released** by a patient examined out of turn is a vacated place and follows this invariant. The patient in the room occupies no rank but holds the doctor, which pushes later only the appointments whose slot the consultation overlaps — never earlier, §12.2a.)*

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
5. **Position allocation.** The booking claims a position, routed per §8.3 — a slot claim (§8.4) onto an unclaimed position from the placement map, or a gap insertion (§8.5, capped at 3) when a typed time is located — among the published appointments, §8.3 — between or inside placed appointments with no unclaimed position there *(amended 2026-10-05, v10)*. The internal ordering key is assigned here, always.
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

> **Amendment 2026-09-20, Approved v7.5 — named side effect of widening `is_live` (§8.3, §20.1 R10).** `is_live` is shared between this constraint and the newly re-scoped `v_sv_sk_uq`. Widening its definition to also exclude `no_show` (currently it excludes only `cancelled`) means a `no_show` visit's attendee name **also** becomes available for a fresh booking by the same account in the same session — not only a cancelled visit's, as today. This is a deliberate, named consequence of R10, consistent with §11's framing that a no-show patient is not coming back, and is called out here explicitly so it is confirmed by the product owner rather than discovered later in QA.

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
- A patient **never sees a number that is later replaced.** This is why "no number yet" is a real state rather than a placeholder — and it is now the *rare* case rather than the universal one. *(Amended 2026-10-05, v11: an appointment examined out of turn gives its number up; while it is with the doctor — and after — it shows none, never a different number and never the "assigned when you are called" copy below, which is for a **waiting** patient who has not yet been given a number.)*
- Once assigned, the number never changes — not by a later booking, insertion, cancellation of *someone else*, delay, over-capacity addition, override, or status change. *(Amended 2026-10-05, v8: the sole release is the holder's own appointment being vacated — cancelled, no-show, postponed away — which sets its `queue_number` to NULL; the number then belongs to the place and is reissued only to that place's next occupant (§8.3.2). A patient is never shown a number that is later replaced: a vacated appointment publishes no number at all.)* *(Amended 2026-10-05, v11 — "the sole release" now has **three causes**: the holder's appointment is cancelled (a postponement's source is cancelled in place), becomes a no-show, or is **examined out of turn** (§10). In the third case the appointment stays `in_progress` and then `completed`, so the release is recorded in `visits.place_released_at` and the `Visit` model clears the number exactly as it does for the first two; the number returns to the place and goes to its next occupant (§8.3.2 item 12). No other patient's number changes.)*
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

A clinic employee **may continue adding patients manually after the Daily window has closed**, and at any other time. These additions route per §8.3 — a slot claim when one is available, gap insertion only when the typed time is located between or inside placed appointments with no unclaimed position there (§8.3, §9; amended 2026-10-05, v10) — and never reopen the window or re-run distribution.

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

**Effects, and only these.** On success the session records `actual_started_at`, and the accumulated Pre-Start Delay is frozen (§12.3a) and recorded in `accumulated_delay_seconds`. *(Amended 2026-10-05, v9: the frozen value is kept for continuity, the banner and the API, but it is the session's **start floor**, not a flat term added to every appointment — §12.3a.)*

**What it does *not* do.** It assigns no `queue_number`. It changes no `queue_number`. It reorders nobody, re-keys nobody, and re-runs no distribution. Its only effect on Expected Time is via the frozen delay, which since v9 is the start floor (§12.3a). The floor after Start equals the live pre-start floor at the instant of Start and does not grow afterwards, so nothing published jumps when the session starts.

**No actor is recorded.** `actual_started_at` records *when*, never *who*. Consistent with §19, no audit trail is required for this action, and no `started_by_staff_id` field exists in the data model, the request, or any API response. This is a deliberate decision, not an omission.

**Idempotency — a property of the transition itself.** Starting a session is an **idempotent state transition**, independently of the `Idempotency-Key` mechanism in §17:

- A Start request against an **already-started** session returns **success with the session's existing state** — including when no `Idempotency-Key` was supplied at all. It is not an error and not a conflict.
- **`actual_started_at` is never rewritten** by a repeat request. The first successful Start fixes it permanently.
- Consequently a secretary double-clicking the button, or a client retrying over a flaky connection, is always safe.
- Where an `Idempotency-Key` *is* supplied, §17 applies additionally — the two mechanisms compose and neither replaces the other.

**Concurrency.** Two simultaneous Start requests must result in exactly one write of `actual_started_at`. The transition executes under a row lock on the session, and the loser observes the winner's value and returns it (§21.10).

**Before the session is started.** Patients must be told plainly that the doctor has not begun examinations, and must **never** be shown a state implying examinations are underway merely because the clock passed the Planned Start. Bookings continue to be accepted normally throughout, subject to §7.7 and §18 — a late doctor blocks no booking.

**Confirmed activation through "Examine now" — v11.** *(Amendment 2026-10-05, v11.)* Start remains an explicit staff action, and so does the one other route to it. When an employee presses "Examine now" (§10) on a session that is **not running**, the server starts nothing on its own: it answers `409 SESSION_ACTIVATION_REQUIRED` — a confirmation, not a refusal — naming what is needed (`start` for an open session that has not been started, `resume` for a paused one that has) and, when a paused session still has a patient in the room, who that patient is, so that one dialog can say "resume the session, end X's consultation, start Y's". Only when the employee confirms (`confirm_session_activation`) does the same request, in one transaction under the session row lock, start the session — recording `actual_started_at` and freezing the pre-start delay at the last displayed five-minute step exactly as Start does (§12.3a) — or resume it (§14.2), and then examine the patient named. Rules:

1. **It admits nobody else.** The plain Start and Resume actions admit the first waiting patient (`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md` §3a); the activation inside "Examine now" does **not**, because the patient the employee named is the one who goes in.
2. **The planned-start precondition stands, absolutely.** Before the Planned Start the request is refused with the same validation error as Start (`422 VALIDATION_FAILED`, naming the planned start) — it is never offered for confirmation and the confirmation flag does not relax it. A `completed` or `cancelled` session is refused with `409 SESSION_NOT_ACTIVE`, and so is a session that is paused and was **never started** (it must first be resumed through the ordinary controls).
3. **Same properties as Start.** No actor is recorded; it is idempotent as a transition (a session that is already running ignores the confirmation, and `actual_started_at` is never rewritten); it assigns no queue number, changes none and re-keys nobody. Resuming records the interruption exactly once (§14.2).
4. **Authorized as the actions it performs.** The caller must be permitted to examine the visit and, when confirming an activation, to start and to resume the session in its clinic; another clinic's staff start nothing.

The request checks, in this order, the **visit's eligibility** (`409 INVALID_STATUS_TRANSITION` if it is not waiting), then the **session state**, then the **current patient**: ending a consultation already in progress needs its own confirmation (`confirm_end_current`), and a request that confirms only the activation while someone is in the room is answered `CURRENT_PATIENT_EXISTS` and **everything is rolled back**, leaving the session as it was. A server that asks again for something already confirmed must not trap the client in a dialog loop. Nothing in this paragraph changes what Start does when it is invoked on its own.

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

**Advance window (v7.5).** An **Advance** booking must start inside the planned duty — its position's planned start (the undelayed `S + (p − 1) × D`) must be **before the planned end**. *(Amended 2026-10-05, v10: for a placement made at a typed time — a directed claim included — the check is judged by the typed time, not by the grid position.)* It may run past the planned end once it has started: only its start is constrained. Delay can still push its published Expected Time later, which is allowed. A **patient's** Advance booking that would take a position starting at or after the planned end is **refused** — no Visit, key or number is created. A **staff** Advance booking in that situation proceeds only after an explicit confirmation (§8.4a). **Daily appointments are not limited by the planned window:** they may be placed later, between existing appointments, or after the planned end, subject to capacity (§18) — a patient is never refused merely because the booking count is below `max_patients`, and at or over capacity a patient is refused while staff proceed only on the over-capacity confirmation (§18.4).

**Staff over the Advance quota (v7.5).** The Advance quota `Q` is a ceiling for patients. A **staff** booking classified `advance` (the window has not opened for that day) when the Advance count has already reached `Q` is warned about and proceeds only on explicit confirmation. It **remains `advance`** — the channel follows creation time, never the creator — and counts in `A`, so Daily Capacity `C − A` (§6.1) shrinks by one. It does not by itself set `is_over_capacity`, which is measured against total capacity only (§18.3). It takes the first free position of any label, since the quota's own positions are used up. The warning shows the quota, the Advance count now and after, and Daily Capacity now and after.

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
| Who creates it | Clinic employee, typed time located **between or inside placed appointments**, where **no unclaimed position lies** *(v10)* | Clinic employee, typed time located where **an unclaimed position lies** between the neighbours *(v10)* | Clinic employee, **no time specified** — or **any patient booking** |
| Where it lands | Right after the appointment the typed time falls inside, or between the two ranks it falls between, at a key strictly between theirs (routing below) *(v10)* | That unclaimed position — its key and number; it is not found by mapping the time onto the grid *(v10)* | The first empty place at-or-after the current moment — an unclaimed slot or a vacated place (§8.3.2) |
| Position known in advance? | No — determined at insertion time | Yes — it is a specific reserved slot | Yes — the pattern reserved it; which one is picked at claim time |
| Subject to the 3-per-gap cap (§8.5)? | **Yes** | **No** | **No** |
| Capacity constraint | The cap itself | Daily Capacity (§6.1, §18) for a Daily-labelled slot | Daily Capacity (§6.1, §18) for a Daily-labelled slot |

> **Amendment 2026-10-06, v12 — route (c′): a place the employee chose.** A staff booking may name one of the places offered to it (`slot_key`, `GET /sessions/{id}/available-slots`) instead of leaving the time empty or typing one. It is **route (c) with the employee choosing among the candidates** rather than the search taking the first: the same places (this section's "Available slot" and §8.3.2), the same key and number (a vacated canonical place hands over its own number; a vacated insertion place stays unnumbered), **no cap** (§8.5), the capacity of §6.1 / §18. A named place is looked up among the places offered **now, under the session lock** (§17); one that has gone is refused, nothing is created. A booking that names a place is not routed by a typed time (§8.4a) — the two exclude each other.

**"Available slot," defined.** A slot is available if it is a position in the placement map (§6.3.2) — whether labelled Advance or Daily — that no active booking has yet claimed. This includes an Advance-labelled position nobody filled with an Advance booking: consistent with §6.1, unused Advance allocation flows to Daily use, so a Daily claim may take an unfilled Advance-labelled slot exactly as it would take a Daily-labelled one.

> **Amendment 2026-09-20, Approved v7.5. "Available" widened to include a vacated slot, for route (c) only.** Previously a position occupied by a `cancelled`, `no_show`, or same-day-postponed-away visit was **not** available — its internal key stayed "historically attached to that cancelled record" (§11) and only a fresh gap insertion (§8.5) or an unrelated unclaimed slot elsewhere could fill the operational gap it left. This is withdrawn **for route (c) only** — a no-time-specified booking, whether patient self-service or a staff addition with no time given. For route (c)'s forward search alone, a position also counts as available when:
>
> - it is an unclaimed placement-map position (unchanged), **or**
> - it is a placement-map position within the **current session** whose only occupying visit is now `cancelled`, `no_show`, or was the source row of a same-day postponement (cancelled in place per §11a.1) — i.e. its occupying visit's `sort_key` is still set but the visit is no longer live.
>
> The forward, earliest-first search (route c, above) treats both kinds of candidate positions identically, in chronological order — there is no priority order between "never claimed" and "vacated"; whichever is earliest wins.
>
> **Route (a) gap insertion and route (b) staff-directed-time claims are unaffected.** A gap insertion at a typed time still never reuses a vacated key (§11 is otherwise unchanged), and a staff-directed time that names a specific vacated slot is still handled as today (a gap insertion or a slot-claim per the existing routing decision) — this amendment only widens what route (c)'s *forward search* is permitted to consider. *(Superseded by v10 — §8.3: a typed time that falls inside a vacated place's window now takes that place — its key and, if it has one, its number — instead of gap-inserting after it.)* *(Amended 2026-10-05, v8: the forward search may now also consider a vacated gap-insertion place, for staff only — §8.3.2.)*
>
> **The new booking claims the identical `sort_key`.** This is possible because `v_sv_sk_uq` (the unique index guarding `sort_key`) is re-scoped from `(session_visit_id, sort_key, is_active)` to `(session_visit_id, sort_key, is_live)` — see §20.1 R10 and §20.3 G5. The vacated visit's own row is left in place as a record: its `sort_key` and `status` (and `requested_slot_time`) stay exactly as they are. *(Amended 2026-10-05, v8: its `queue_number` is no longer retained — it was released when the visit was vacated and is now held by the new occupant; see §8.3.2.)* "History is not reclaimed" continues to mean what §11 says — only the *place*, not the historical row, becomes claimable again.
>
> **Numbering — the v7.5 "fresh number" correction is withdrawn in v8.** *(Amended 2026-10-05, v8.)* v7.5 gave the new booking a fresh number because the vacated row still held the position's own number. Under v8 the vacated row gives that number up when it is vacated, so the occupant of a vacated canonical position takes **that position's number** (`queue_number = position`), exactly like an ordinary slot claim. Its internal key and Expected Time are the reused place's own (§12.1/§12.1a, §12.2a). Legacy live rows that already hold an earlier fresh number are never renumbered; the append-past-the-map path keeps a guard so a new number never collides with a live one (§8.3.2).
>
> **Expected Time** is computed the normal way for the position it claims (§12.1/§12.1a, or its v7 §12.2a successor). Nothing about §8.4 or §12 changes for this booking beyond widening which positions its forward search may consider and the numbering correction above.
>
> **This does not relax capacity or channel gating.** §7.7 and §18 are evaluated exactly as for any other route (c) booking — a Daily booking still may not claim a vacated Advance-labelled or Daily-labelled slot before the Daily window opens (invariant 16), and capacity is still checked under the session lock. This amendment only widens *where* the forward search is allowed to look; it never changes *whether* the resulting booking is permitted.
>
> **Worked example.** A 5-position session, all claimed: `#1 #2 #3 #4 #5`. Appointment `#3` is cancelled: its row stays as a record at the same internal key but **loses its number**, and the place still reserves one `D` in the cascade (nobody behind it moves earlier). A new patient books with no time specified. Under the pre-v7 rule the forward search would find no unclaimed in-map position. Under v7.5/v8, place 3 — the first empty place, provided its cascaded Expected Time has not elapsed (§8.3.2) — is available and the new booking claims it directly: it receives **number 3** (the place's number), its internal key is the place's own key, and its Expected Time is that place's ordinary Expected Time (never earlier than the place already had, §12.2a). Nobody else's number, key or time changes.

**Availability is not permission.** A position being unclaimed says only that it is *free*; it never says the requester may take it. Whether this booking may be created at all is decided earlier, at §4 step 3 (channel, §7.7) and step 4 (capacity, §18). In particular, a Daily-labelled position sitting unclaimed before the Daily window opens is **not** bookable by a patient and must not be presented as such (invariant 16).

**Routing decision, evaluated in this order:** *(Rewritten 2026-10-05, v10. Superseded by v10 — §8.3: the v7.5 routing mapped the typed time onto the delay-adjusted grid, `S + (p − 1) × D + Δ`, to a position and, when that position was claimed or vacated, made the booking a gap insertion after its occupant. `SessionPlacement::positionAt`, the grid mapping, is removed. The case that motivated the change: the screen showed slot 6 at 03:20–03:30 and slot 7 pushed to 03:40; the employee typed 03:30; the grid mapped 03:30 to the claimed position 7, the booking became an unnumbered insertion behind it and was published at 03:50 — twenty minutes later than typed.)*

A typed time `T` is **located among the appointments as published** — the times staff see on screen, which come from the cascade (§12.2a) and routinely differ from the grid (a queue pushed by an overrunning patient, promised times, the start floor). Every rank — live appointment or vacated place — holds a window `[published start, effective finish)`: the finish is the recorded end for a completed appointment, `now` for a running one that has overrun, otherwise start + `D` (`ExpectedTimeCalculator::cascadingTimeline`, `SessionPlacement::locate`). Windows are **half-open**: `T` exactly at a start is inside that window; `T` exactly at a finish is free time.

1. **No requested time** → **Route (c)**, §8.4.
2. **`T` yields no place** when it is before the duty's planned start, or at or after the point where the duty's positions and everything queued on them run out (`SessionPlacement::endsAt`): the forward search (§8.4 step 1) decides and the employee is told (`moved_to_next_available` or `extra_appointment_on_duty`, §8.4a), unchanged from v7.5. (A booking whose `T` is before the effective start is refused first by the start anchor, §8.4a item 3, and a `T` already before `now` by `REQUESTED_TIME_IN_PAST` — both unchanged.)
3. **`T` inside a vacated place's window** → the booking **takes that place**: its internal key and, if it has one, its number (a numbered position hands over its own number, §8.3.2). A vacated gap-insertion place has no number and is for staff only: a patient, or a postponed patient — who always receives a number (§11a.1) — never takes it, and the booking is then treated as for a live appointment (item 4). *(Replaces v7.5's "a typed time on a vacated place gap-inserts after it".)*
4. **`T` inside a live appointment's window** → the booking goes **right after it, never in front of it** — if a vacated place starts at the moment that appointment finishes, the booking takes that place — and after any live insertions already queued directly behind it that it would otherwise jump ahead of (two walk-ins typed for the same time keep their arrival order). A numbered appointment behind is not skipped: it is pushed later, as an insertion always pushes (§8.5 step 4). The employee **confirms first**: `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with the adjustment `placed_after_overlap` and the exact `placement_time` = `max(T, the finish of the rank ahead)`, under the §8.4a rules — nothing is created, the confirmation is bound to the outcome shown, and it is recomputed under the session lock.
5. **`T` in free time between two ranks** (or before the first, or after the last) → the booking goes **between them as typed, with no confirmation**. It is published at exactly `T`, unless the next rank starts before `T + D`, in which case that rank is pushed later as for any insertion.
6. **"Goes after / between", resolved in this order** (items 4 and 5): **first**, an **unclaimed (never-claimed) map position lying strictly between the two neighbour keys is claimed** — route (b): its key and its number, `requested_slot_time` = `T` literal. If several lie there, the one whose own window (`nominal + Δ`, the delay-adjusted slot) holds `T` is taken, else the one nearest to `T`, else (equal distance) the earliest. **Only when there is none** is the booking an **insertion** — route (a): a key strictly between the neighbours' keys (the midpoint of the room left, inside the canonical gap that follows the rank ahead), capped at 3 keys ever issued per gap (§8.5); a 4th is refused as before. Vacated positions are ranks, so they are neighbours, never "between".
7. Does none of the above yield a position, and is the requester **staff**? → **Append beyond the map**, §8.3.1. A patient is refused instead.

The Advance-window check (§7.7) for a typed placement — a directed claim too — is judged by the typed time, not by the grid position. Nothing here moves any existing appointment earlier, renumbers anyone else, or reads `queue_number` or Expected Time as an ordering authority (§12.7).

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

**Amendment 2026-10-05, v8 — vacated extra places.** A vacated "extra appointment" position (a position beyond `C` that a staff append once occupied) is a vacated place like any other. The staff append path **reuses** it — the first such place whose cascaded Expected Time has not elapsed — before opening a new extra position at `max(C, highest claimed position) + 1`. The occupant takes that position's number; the append-past-the-map path keeps a guard so a new number never collides with an existing live number (§8.3.2).

### 8.3.2 Vacated places — v8

*(Approved 2026-10-05, v8. Supersedes the v7.5 "fresh number" correction in §8.3 and every statement in §11, §11a.1, §20.3 G5 and §21 that a vacated appointment keeps its `queue_number`.)*

A **vacated place** (§2) is a position/key whose appointment was `cancelled`, became `no_show`, or was postponed away (same day = cancelled in place, §11a.1), and which no live appointment currently occupies.

1. **The vacated appointment becomes a record only.** It keeps its row, `status`, `sort_key` (its memory of the place) and `requested_slot_time`, and publishes no Expected Time. It **loses its `queue_number`** (set to NULL; enforced by the `Visit` model on any save that moves the status to `cancelled` or `no_show`). The number returns to the place. This applies identically to a normal numbered position **and** to a gap insertion — there is no special case. No other patient is renumbered (invariant 5 holds for everyone else). The queue-number sequence may therefore contain gaps (invariant 10).
2. **The place stays part of the queue and still reserves one consultation duration `D`** in the Expected-Time cascade until someone occupies it (§12.2a). Nobody behind it moves earlier: §12.6, §13 and invariants 7 and 8 are fully preserved, with **no exception**. Reusing a place changes no other appointment's time, number or key.
3. **One rank per place, not per row** (§12.2a, v8). All rows sharing one `sort_key` form one rank; the live occupant, if any, supplies its state, and a place with no live occupant is a hole.
4. **Reuse by a no-time booking (route c) — "first empty place".** The forward search (§8.4 step 1) takes the first available place in queue order: an unclaimed placement-map position, a vacated canonical position, or — staff only, item 6 — a vacated gap-insertion place. A **vacated** place is available only if its **cascaded Expected Time** (the rank start time computed by the §12.2a cascade) has not elapsed (`>= now`); an elapsed vacated place is skipped, so no Expected Time is ever published in the past (§8.4, §21.14). An **unclaimed** map position is judged by its slot on the **delay-adjusted timeline** (§8.4a, `S + (p − 1) × D + Δ`) — the time it would be shown. *(Before v8 the test used the undelayed grid time for both kinds, which in a delayed queue wrongly skipped places whose published time was still ahead; the unclaimed-position half is amended 2026-10-05, v8.1.)*
5. **Numbering on reuse.** The occupant of a vacated canonical position takes **that position's number** (`queue_number = position`). The v7.5 "fresh number" rule is withdrawn. Legacy live rows that already hold an earlier fresh number are never renumbered.
6. **A vacated gap-insertion place** is reusable by a **staff** no-time booking only. The occupant takes the same key and stays **unnumbered**, like any gap insertion (§5, "assigned at call time"). A **patient** booking never takes it (a patient is never given an unnumbered place), and a **postponement's re-booking** never takes it either (§11a.1: a postponed patient always receives a new number). An insertion carries no distribution label, so an **Advance** booking never takes it either (Advance takes only Advance-labelled places, §8.4). Reusing it creates no new key, so it does **not** consume the 3-per-gap cap; the cap itself still counts every key ever issued in the gap (§8.5).
7. **Vacated places beyond the map (§8.3.1)** are reused by the staff append path before a new extra position is opened.
8. **Channel and capacity are unchanged.** A Daily-labelled place is still not takeable by a patient Daily booking before the Daily window opens, and an Advance booking takes only Advance-labelled places (§7.7). Capacity and the immutable `is_over_capacity` snapshot (§18) are evaluated exactly as for any other booking.
9. **Cancellation takes the session row lock first**, before touching the visit, exactly like booking creation and session start (§17). A concurrent booking therefore cannot take a place while it is being vacated.
10. **Template-edit cascade (§6.3.2 amendment, 2026-09-25).** When the strictly-future cascade changes a session's `start_time`, a vacated appointment's `requested_slot_time` is shifted by the same delta as every live one, in the same pass. A hole's literal time is part of its baseline (§12.2a); left alone it would keep the place pinned to the old start. This is the same single permitted trigger — no other event writes an existing visit's `requested_slot_time`.
11. **A typed time inside a vacated place's window takes that place (v10, §8.3).** *(Amendment 2026-10-05, v10.)* A vacated place holds a window like any other rank, so a staff-typed time that falls in it is placed there — the place's key and, for a numbered position, its number; a vacated gap-insertion place only by staff, unnumbered. This replaces v7.5's "a typed time on a vacated place gap-inserts after it". A postponement's re-booking never takes a vacated gap-insertion place (item 6).
12. **A place released by a patient examined out of turn is a vacated place (v11, §10).** *(Amendment 2026-10-05, v11.)* When a patient is examined ahead of at least one appointment still waiting, their appointment keeps its row, `status`, `sort_key` and `requested_slot_time` but **gives up its `queue_number`**: `visits.place_released_at` is set and the `Visit` model clears the number, as it does for a cancelled or no-show visit. The place it held is from then on a vacated place under items 1–11 — it still reserves one `D` in the cascade (the patient in the room publishes no Expected Time of their own, so nobody behind moves earlier) and the next booking may take it. The difference from a cancellation is that the former holder is **in the room**: the appointment is `in_progress` and then `completed`, stays counted in capacity (§18) and still blocks a duplicate booking of the same attendee (`is_live` is unchanged, §4.1). It is **the same row** — same `id`, same history — and **cannot return to waiting** (§10). The release happens under the session row lock (the session first, then the visit), so a concurrent booking cannot take the place while it is being released (§17).
13. **Numbering and reuse of a released place (v11).** The occupant of a released **canonical** position takes that position's own number (`queue_number = position`), exactly as for any vacated canonical position (item 5). A patient with no number — a gap insertion examined out of turn — releases only the place: a released **gap-insertion** place is reusable by **staff only**, stays **unnumbered**, consumes no 3-per-gap cap and is never given to a patient booking or to a postponement's re-booking (item 6). A released place is available to the forward search only while its **cascaded** Expected Time has not elapsed (item 4, unchanged). The key was issued, so it keeps counting toward the 3-per-gap cap (§8.5).
14. **The database lets the next occupant share the key (v11, §20.1 R16).** The unique index `v_sv_sk_uq` is scoped to `(session_visit_id, sort_key, holds_place)`, where `holds_place` is a generated column that is 1 while the row is not deleted, is not `cancelled` or `no_show` and has not released its place (`place_released_at IS NULL`), and NULL otherwise. A released row therefore stops occupying its key and the next booking can take it, while a key still has at most one occupant at a time. `is_live` is deliberately **not** widened: it also guards one booking per attendee (`v_sv_cp_an_uq`, §4.1), and the patient being examined must keep blocking a duplicate of themselves. The model helper `Visit::holdsItsPlace()` is the single application-side answer to "is this place taken?".

### 8.4 Slot claim (routes b and c — the normal path for every booking)

*(Retitled in v5. Formerly "routes b, c, and the patient post-start Daily claim". A patient's booking is no longer a special post-start case: **every** patient booking is a route (c) slot claim, whether made weeks ahead or mid-session.)*

This is the shared mechanism behind every ordinary booking: any patient booking, a staff-directed booking at a time that lands on an unclaimed slot (route b), and a staff-directed booking with no time specified (route c). All claim an unclaimed position from the placement map (§6.3.2) — none squeezes between two arbitrary neighbours, and **none is subject to the 3-per-gap cap in §8.5**.

1. **Which slot:**
   - Patient booking, or staff route (c) — no time given: the **first empty place at-or-after the current moment** carrying a label the booking's channel may take, searching forward only — an unclaimed slot or a vacated place (§8.3.2). An unclaimed slot is skipped when the time it would be shown — its slot on the delay-adjusted timeline, `nominal + Δ` (§8.4a) — has already passed *(Amended 2026-10-05, v8.1; before it, the undelayed nominal time was tested)*; a vacated place is skipped when its cascaded Expected Time (§12.2a) has already elapsed *(Amended 2026-10-05, v8)* — no patient is ever given an Expected Time in the past.
   - Staff route (b) — a time was given: the unclaimed position lying strictly between the two neighbours the typed time is located between (§8.3 routing, item 6) — it is not found by mapping the time onto the grid *(Superseded by v10 — §8.3: previously "the specific unclaimed slot that time maps to")*. **Corollary, amended 2026-09-16 (v6.4), further amended below (v7.5):** if that specific slot's nominal time has already passed by the time the request is made, the request is **refused outright** (`REQUESTED_TIME_IN_PAST`) rather than silently substituted with route (c)'s forward search, as this corollary read before v6.4. The caller named a specific clock time; confirming a different one without their knowledge is exactly what §11a.4 already forbids for postponement, and there is no principled reason booking should differ. A caller who wants "whenever" already has that option — omit the time and let route (c) run.
>
> **Amendment 2026-10-03, v7.5 — the 2026-09-20 drift proposal is replaced; see §8.4a.** The earlier draft proposed, for a requested time that was still in the future but whose position had been overtaken by delay, to propose the nearest free slot and ask for confirmation. That situation no longer arises: a typed time is mapped onto the **delay-adjusted** timeline and kept exactly (§8.4a), so its published time is never in the past. A literal requested time already before `now` is still refused outright with `REQUESTED_TIME_IN_PAST`.
> **Amendment 2026-10-06, v12 — a staff booking may name the place.** Instead of taking the first place this search would consider, a staff booking may name one of them (§8.3, route (c′)); it takes it if, under the session lock, it is still among them, otherwise it is refused (`SLOT_NO_LONGER_AVAILABLE`). The elapsed-time and number conditions above are the search's own. The label condition is the search's own **on a future day**; on **the current day every remaining place is a Daily place** (§6.1) and is offered whatever its label. The booking's classification is unchanged (§7.7).
2. That slot's internal ordering key is assigned to the new booking.
3. No existing entry — Advance or Daily — is modified.
4. **The booking receives its `queue_number` immediately** (§5), since a slot claim by definition takes a numbered position that nobody holds. *(Amended 2026-10-05, v8: a reused vacated canonical position takes that position's number, which the vacated appointment gave up — §8.3.2.)* *(Changed in v5: v1–v4 left a slot claim unassigned until call time, because numbering was batched at the queue run. It no longer is.)*

This never arbitrarily reorders existing appointments, never renumbers anyone, and never replaces an already-assigned `queue_number` — it simply fills a position the map always allowed for exactly this purpose. Its capacity constraint is the applicable capacity in §18 and §6.1 — never the insertion cap, which does not apply here.

### 8.4a Typed times, the delay-adjusted timeline and confirmation — approved v7.5

*(Rewritten in v7.5. The 2026-09-20 draft of this section proposed a "schedule-drift" propose-then-confirm against the undelayed grid. Product-owner decisions D1–D8 replace it with the rules below.)*

**1. The timeline (D1) — amended 2026-10-05, v10.** *(Superseded by v10 — §8.3: a typed time is no longer mapped onto the delay-adjusted grid to a position; it is **located among the appointments as published**. The delay-adjusted slot described next now only judges an unclaimed position's own window when several lie between the neighbours (§8.3 item 6) and drives the forward search, §8.4 step 1.)* The delay-adjusted timeline: position `p`'s slot starts at `S + (p − 1) × D + Δ`, with `Δ` the same flat delay Expected Time uses (§12.3a before the session starts, the frozen `accumulated_delay_seconds` after). With no delay the two timelines are identical. *(Amendment 2026-10-05, v9: this delay-adjusted slot time — `nominal + Δ` — is also exactly the **promised time** a no-time booking keeps (§12.2b, §12.3a). Here `Δ` is the whole session delay, start delay plus interruptions, even though Expected Time itself no longer adds the start delay flat to every appointment.)* Slots are half-open `[start(p), start(p) + D)`; a time falls in exactly one. Per-consultation overrun of the patient currently in the room (§12.2a) is **not** part of this mapping — it moves later appointments through the cascade after the fact.

**2. The typed time is kept exactly (D1, D2).** A directed slot claim (route b) and a gap insertion (route a) both store the time as typed in `visits.requested_slot_time` — it is **not** rounded to a slot start. Combined with §12.2b this means a new appointment's initial Expected Time is the typed time unless the appointment immediately ahead of it is itself running past it; only delay that occurs **after** the appointment exists moves it later, exactly as it moves every other appointment, and never earlier. *(Amended 2026-10-05, v10: this holds for an insertion too — its `requested_slot_time` is always exactly the time typed and is never shifted at creation; Decision B, §12.2b, is withdrawn.)*

**3. The start anchor (D4).** A requested time is refused outright with `REQUESTED_TIME_BEFORE_SESSION_START` when it falls before the duty effectively starts: the **planned start** while the duty has not started (a plan is all there is), **strictly after `actual_started_at`** once it has. The check follows the refusal of a time already past (`REQUESTED_TIME_IN_PAST`, §8.4 corollary), runs under the session lock and, for a booking, applies equally to a staff booking and to the booking half of a different-day postponement. (A same-day postponement cannot reach a time before the start: the published time it moves from is never before it, and §12.6 forbids moving earlier.)

**4. Nothing differing from the request is applied silently (Inv. 1).** When the placement would differ from what the employee typed, the request is **not** executed. The server answers `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` carrying `adjustments`, the exact `placement_time` that would result, and a message in clinic language stating what will happen. Nothing is created, keyed or numbered. The adjustments are:

| Adjustment | When | What the employee is told |
|---|---|---|
| `moved_to_next_available` | The typed time falls outside the duty's positions, so route (c)'s forward search places the booking | The next available slot and its time |
| `extra_appointment_on_duty` | Nothing is available, so staff are appended after the last position (§8.3.1) | That an extra appointment is added after the last one |
| `placed_after_overlap` | The typed time falls inside a live appointment's window, so the booking goes right after it (§8.3, v10; replaces `gap_collision_shift`, which no longer exists) | The time it will be published at: the later of the typed time and the finish of the appointment ahead |
| `outside_advance_window` | A staff Advance booking starts at or after the planned end (§7.7) | That it is an Advance booking past the planned end |

The adjustments are now exactly `moved_to_next_available`, `extra_appointment_on_duty`, `placed_after_overlap` and `outside_advance_window` *(amended 2026-10-05, v10)*. A typed time that falls in free time between two ranks, or on an unclaimed position, needs no confirmation: it is placed as typed.

> **Amendment 2026-10-06, v12.** The adjustments above exist because a **typed** time can differ from where the booking lands. A booking that names a place (§8.3, route (c′)) types no time, so `placed_after_overlap` and `moved_to_next_available` cannot arise. `outside_advance_window` still applies (an Advance place starting at or after the planned end), and so do the staff Advance-quota and over-capacity confirmations. **A chosen extra appointment past the last position carries `extra_appointment_on_duty`**: the offered list shows only times, so nothing else tells the employee that this one is not a regular position of the day.

The same request with `confirm_schedule_drift` succeeds. The confirmation is **bound to the outcome shown**: the client echoes `placement_time` as `confirmed_placement_time`, and the server honours the confirmation only if the placement recomputed **under the session lock** still lands at that time; otherwise it asks again rather than accept a stale confirmation. (A client that sends the flag without the echo is accepted for backward compatibility.) The same rules and the same payload apply to a same-day postponement (`POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED`, §11a) and to the booking created by a different-day postponement; the postponement's own preview-and-confirm flow (§11a.4) is unchanged and additive.

**5. Language.** Every confirmation shown to staff speaks in clinic terms — "الدوام" rather than the session, and plain statements of what will happen — never "snapped to grid", "schedule drift" or "append beyond map".

**What does not change.** §8.5 step 4's automatic later-shifting of neighbours when an insertion would otherwise land past a published Expected Time; the 3-per-gap cap and its counting (§8.5); internal keys, `queue_number` assignment, `is_over_capacity`, row locking and idempotency.

### 8.5 Gap insertion (route a), and its cap

A clinic employee inserting a patient at a time that falls **between two appointments that already hold internal keys** — a walk-in with no free slot nearby, a same-day-cancellation replacement squeezed at a busy point, or an authorized over-capacity addition at a specific moment — uses gap insertion:

1. The employee selects an intended time that falls between two already-placed neighbours, or inside one (§8.3).
2. The two neighbouring appointments whose **Expected Times** surround that intended time are identified — **by their published times** (their windows, §8.3); a time inside a live appointment's window goes right after it. *(Amended 2026-10-05, v10: restates the original wording; v7.5 had located the neighbours through the planned grid.)*
3. A new internal key strictly between the two neighbours is allocated to the inserted booking — the midpoint of the room left, inside the canonical gap that follows the rank ahead — **but only when no unclaimed map position lies strictly between them**; if one does, it is claimed instead (§8.3 item 6, route b).
4. **Neither neighbour's `queue_number` nor internal key is modified.** However, if the inserted appointment's duration would otherwise place it later than an existing neighbour's already-published Expected Time, that neighbour and every appointment after it are shifted **later** as necessary (§12.5, §13) — never earlier, never re-numbered, never re-keyed. Shifting Expected Time is not the same as modifying identity or order, and is required, not forbidden.
5. The inserted patient's `queue_number` **stays unassigned until they are called** (§5). This is the one remaining case where a booking has no number at creation, and it is unavoidable: a gap insertion sits *between* two numbered positions and so has no number of its own to take. Assigning it the next unused integer would misrepresent its position; renumbering its neighbours to make room is forbidden by invariant 5.

   **Worked example.** A queue holds `#1 · #2 · #3 · #4 · #5`. An employee inserts a patient at a time falling between `#4` and `#5`. The new booking takes an internal key strictly between theirs — it is correctly seen fifth, before `#5` — but `#4` and `#5` keep their numbers unchanged, and the inserted patient is shown the approved "assigned when you are called" copy rather than any number.

**Insertion cap.** At most **3** gap insertions may sit between the same two originally-adjacent appointments. *(Clarified in v7.5, no behaviour change: the cap counts **every** insertion ever placed in the gap, including those since `cancelled`, `no_show` or postponed away. Vacated rows keep their internal key (§11) — their `queue_number` is released, v8, but the key is retained as the place's memory; excluding them was considered and rejected, because the 1000-wide key space of §8.2 is sized on exactly this count.)* *(Amendment 2026-08-22 — supersedes the earlier "no cap on insertions" decision, I1. That decision is withdrawn for this mechanism.)* This cap does **not** apply to §8.4 slot claims (routes b, c, or the patient post-start Daily claim), which are governed by Daily Capacity instead.

**On a 4th gap-insertion request between the same two neighbours:** the request is **rejected with a clear error** stating the gap is full. The employee must choose a different position — a different neighbour pair, or an available slot elsewhere (route b/c). The addition is not silently placed elsewhere and not force-allowed with a warning; it fails outright, distinctly from the over-capacity warning behavior in §9 and §18, which is a different situation (total capacity, not gap density) with a different rule.

> **Amendment 2026-10-05, v8.** Reusing a **vacated gap-insertion place** (§8.3.2 item 6) by a staff no-time booking creates no new key, so it does **not** consume the 3-per-gap cap. The cap itself is unchanged: it still counts every key ever issued in the gap, including keys whose appointment was since cancelled, no-show or postponed away.

**Amendment 2026-09-16, v6.4 — an intended time that has already elapsed is refused, not silently inserted.** This section never previously compared the two neighbours' Expected Times to the current moment: an employee naming a time that fell between two already-elapsed neighbours (routine, once a session is well underway) still produced a gap insertion, whose Expected Time — derived from rank alone, per §12.1a, since a gap insertion owns no slot — could itself already be in the past. The rule is now the same one §8.4's route (b) corollary states above: an explicit intended time already elapsed by the time the request is made is **refused outright** (`REQUESTED_TIME_IN_PAST` for a manual booking, `POSTPONE_TIME_IN_PAST` for a same-day postponement's `target_time` or `shift_minutes`-derived time — `PostponementService` routes through this identical mechanism), never silently redirected or silently squeezed in regardless. The employee must name a time that has not yet elapsed, or omit the time and let §8.4's forward search decide.

> **Amendment 2026-10-03, v7.5.** A gap insertion at an explicit time is subject to §8.4a: a literal time already before `now` is refused (`REQUESTED_TIME_IN_PAST`), a time before the effective start is refused (`REQUESTED_TIME_BEFORE_SESSION_START`), and a gap insertion that would be moved later to clear a sibling is confirmed first (`gap_collision_shift`). The 2026-09-20 neighbour-drift proposal is replaced. *(Superseded by v10 — §8.3: `gap_collision_shift` no longer exists; a typed time inside a live appointment's window is confirmed first as `placed_after_overlap`.)*

> **Amendment 2026-10-05, v10.** A gap insertion is the booking's outcome only when no unclaimed map position lies strictly between its two neighbours (§8.3 item 6); the neighbours are identified by published times, and a typed time inside a live appointment's window goes right after it, after any live insertions already queued behind it (arrival order is kept). The **3-per-gap cap is unchanged**: it counts keys ever issued in the gap — vacated insertions included — and a 4th request is refused as before, never placed elsewhere. An insertion's `requested_slot_time` is always the time typed (§12.2b).

**Admin deletion (v14).** A key removed by an administrative deletion (§11b) no longer exists, and the cap counts the keys that exist. Cancelled, no-show, postponed-away and released rows (§8.3.2) are unchanged: they still hold their key and still count.

---

## 9. Manual Staff Additions

A clinic employee may add a patient manually at any time, including after the Daily window has closed and after the session has passed its planned end.

- The addition routes per §8.3: an unclaimed slot is used whenever one is available (no time given, or a typed time located — among the published appointments, §8.3 — where an unclaimed position lies) — only a typed time with no unclaimed position at that place becomes a gap insertion subject to the 3-per-gap cap (§8.5). *(Amended 2026-10-05, v10; previously "a given time that maps to a free slot".)*
- **A staff booking is not automatically Daily.** Its `booking_channel` is determined by creation time exactly as a patient's would be (§7.7, invariant 3). An employee adding a patient before the Daily window opens creates an `advance` booking.
- **Staff are not subject to the patient-facing Daily gate.** An employee may add a patient before the Daily window opens and after it has closed. Invariant 16 constrains patient self-service only.
- If the resulting total exceeds Total Appointment Capacity, the employee is shown an **over-capacity warning stating how many appointments exceed capacity** (§18.4), and the booking is created only on the employee's **explicit confirmation**.
- Anything that makes the placement differ from the typed time, and a staff Advance booking past the quota or past the planned end, is confirmed first (§8.4a, §7.7).
- *(Amended 2026-10-06, v12.)* A staff addition may instead **name a place from the offered list** (§8.3, route (c′)): the first empty slot, a vacated place or the end of the queue, shown as times. It is placed exactly there if the place is still available under the lock, refused otherwise; the booking's channel is still decided by creation time (§7.7).
- The addition is **never silently rejected for being over capacity**, and never silently accepted either. The employee decides, knowingly.
- Over-capacity status is recorded on the booking at creation time as historical fact and never revised afterwards, even if capacity configuration later changes (§18.3).

---

## 10. Late-Patient Handling

A patient who arrives after their turn has passed **waits at the clinic** until staff can admit them.

- They **keep their existing `queue_number`.** No renumbering, ever. *(Amended 2026-10-05, v11: while they wait. If staff later examine them **out of turn** — some other waiting appointment sits ahead of them in the internal order — they give up their place and number; see "Examine now" below. The system itself still never renumbers anyone.)*
- They are **represented as late in the queue** using the existing `deferred` status internally, which this specification defines to mean *turn passed, patient present and waiting*.
- They are **never** automatically moved to the end of the queue, never automatically given a new number, and never automatically treated as a no-show. The system does not automatically change the patient's queue position or automatically insert them into consultation — only an explicit staff action does either of those things (below).
- **No other patient is pulled forward** because someone is late.

**API visibility — internal term vs. patient-facing term.** `deferred` is an internal status name. The **Staff API exposes `deferred` directly.** The **Patient API must expose a safe, understandable representation instead** — a distinct value or message such as *"late"* — not the raw internal term. Internal terminology is not shown to patients unless the existing patient contract explicitly requires it, and it does not here.

Staff have exactly two actions for a late patient:

1. **Cancel** them (§11).
2. **"Consult this patient now"** — see below.

**"Consult this patient now" is status-only.** *(Superseded by v11 for a patient who goes ahead of others — "Examine now", below. For a patient who is next in line it is unchanged.)* It moves the patient into consultation immediately. It does **not** change their `queue_number`, does **not** change their internal ordering key, and does **not** renumber or reposition anyone else. Its scheduling effect reaches later patients only through the normal delay path (§12.5).

**"Consult this patient now" — "Examine now", v11.** *(Amendment 2026-10-05, v11.)* The action moves the chosen patient into consultation at once, whatever their Expected Time (`POST /api/v1/staff/visits/{visit}/examine-now`, implemented by `ExamineNowService`; operational background in `docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`). It applies to an appointment that is `booked`, `deferred` or (legacy) `called`; any other status is refused with `409 INVALID_STATUS_TRANSITION`. What it does depends on whether the patient is **in turn** or **out of turn**, decided on the **internal ordering key alone** (§12.7 — never `queue_number`, never Expected Time):

- **In turn — status-only, exactly as before v11.** No other waiting appointment (`booked`, `deferred` or `called`) has a smaller key: the patient is simply next, a late (`deferred`) patient who is first in line included. They keep their `queue_number` and key; nobody else is renumbered, re-keyed or repositioned. Its effect on later patients is the normal delay path (§12.5).
- **Out of turn — vacate and occupy.** At least one other waiting appointment has a smaller key. In the same transaction, under the session row lock:
  1. the patient's **place is released** (§8.3.2 item 12): `queue_number` becomes NULL for good — also once `completed` — `sort_key` stays as the memory of the place, and the appointment, the same row with the same `id` and history, becomes `in_progress`; a patient with no number (a gap insertion) releases only the place;
  2. the place is a **vacated place**: it still reserves one `D`, still counts toward the 3-per-gap cap, and the next booking may take it (§8.3.2);
  3. the patient in the room occupies the doctor but **no rank**, so the doctor is held until the consultation ends and the appointments it overlaps are pushed later at once, through the **room-busy floor** (§12.2a); the patient publishes **no Expected Time**;
  4. **nothing else moves**: no other `queue_number` or key is written, and nobody is pulled forward (§12.6, §13).
- **Confirmations come first.** Another patient already in the room is ended (`completed`, `ended_at = now`) only after the employee confirms; a session that is not running is started or resumed only after the employee confirms, and without admitting anyone but the patient named (§7.6, "Confirmed activation through "Examine now""). Both can be asked in one dialog (the activation payload names the patient in the room), and a refused request changes nothing.
- **A released patient cannot go back to waiting.** Moving a patient whose place was released to `deferred` is refused with `409 INVALID_STATUS_TRANSITION` (`details.reason = "place_released"`): the place has been given away and may already belong to someone else. "Did not attend" (`no_show`), completion and postponement still work; a postponed in-room patient is cancelled in place and booked anew with a new number, as every postponed patient is (§11a.1). The refusal does **not** apply to an in-turn patient who has no number (an unnumbered insertion examined in turn kept their place).
- **Auto-advance** after a completion admits the lowest-key **waiting** appointment; a released appointment is never a candidate.

---

## 11. Cancellation and No-Show Behavior

| Event | Effect |
|---|---|
| **Cancellation before the appointment day** | Capacity is freed and becomes bookable again within the Advance scope. |
| **Cancellation on the appointment day** | Advance capacity is **not** reopened. An operational gap is created, which staff may fill with a present patient per §8.3 routing. **Amended 2026-10-05, v8:** the cancelled visit is a **vacated place** (§8.3.2): its row stays as a record with its internal key but **loses its `queue_number`**, and the place still reserves one `D` in the Expected-Time cascade until someone occupies it, so nobody behind it advances. A no-time booking (route c) may occupy the place — a patient or staff for a canonical position, staff only for a gap-insertion place — and a canonical position's occupant takes that position's number. A gap insertion (§8.5) and a staff-directed time (§8.4 route b) are routed on their own merits exactly as before. *(Amended 2026-10-05, v10: a typed time that falls inside the vacated place's window takes that place — §8.3.)* |
| **No-show** | Recorded as such. **Amended 2026-10-05, v8:** like a cancellation, the no-show visit becomes a record only — it **loses its `queue_number`** and its place is a vacated place with the same rules (§8.3.2). |

**In every case:**
- The cancelled or no-show appointment **loses its `queue_number`** *(Amended 2026-10-05, v8 — previously "keeps their `queue_number`")*; the number returns to the place and the sequence simply contains a gap until the place is reused. Cancellation is a status change, not a deletion — the row remains as a record with its internal key.
- **Nobody is renumbered.**
- Cancellation takes the **session row lock first** (§8.3.2 item 9), before touching the visit.
- **No later appointment's Expected Time is moved earlier.** Neither a cancellation nor a no-show automatically advances anyone. An unfilled gap does not pull the queue forward.
- Only an explicit staff action ("consult this patient now", §10) brings a waiting patient in sooner, and even that changes no numbering. *(Superseded in part by v11: "Examine now" on a patient who goes ahead of others releases **that patient's own** place and number — §10, §8.3.2 item 12. It still changes no **other** patient's number or key, and nobody is pulled forward.)*

---

## 11a. Postponement — approved

*(New in v6. This replaces the UNRESOLVED postponement entry carried by §20 in v1–v5. Nothing here is a new mechanism: postponement reuses the placement routes of §8.3 and the numbering rules of §5 unchanged.)*

Postponement moves an appointment **later** — never earlier. It is available for the **same day** or for a **different day**.

### 11a.1 Single-patient postponement

The patient's appointment is **cancelled in place** — keeping its internal ordering key — and giving up its number, §8.3.2 — so the place it vacates still reserves its consultation time and nobody behind it advances (§13) — and a **new appointment** is created at the requested new position. Which mechanism places it is decided by exactly the same routing as any other placement (§8.3):

| The requested new position… | Route | Cap |
|---|---|---|
| is located (among the published appointments, §8.3 — v10) **between or inside placed appointments**, with no unclaimed position there | **Gap insertion** (§8.5) | **Yes — the 3-per-gap cap applies.** A 4th between the same two neighbours is rejected |
| is located (§8.3 — v10) where an **unclaimed position** of the placement map (§6.3.2) lies between the neighbours | **Slot claim** (§8.4) | No |

**Nobody else is touched.** No existing patient is renumbered, no existing `queue_number` changes, and no existing internal key is rewritten. The number sequence may legitimately contain gaps afterwards (invariant 10).

**What happens to the postponed patient's own `queue_number`:**

*(Amended 2026-09-12. v6 kept the number for a same-day postponement; that is withdrawn, for the reason set out below.)*

| Postponement | `queue_number` |
|---|---|
| **Same day** — the patient stays in the same session | **A new number**, assigned by the session's normal rules for the position they move to (§5) |
| **Different day** — the patient moves to another session | **A new number**, assigned by the target session's normal rules, exactly as if this were a new booking there (§5). Their number in the original session is not carried across |

One rule, both cases: **a postponed patient always receives a new number.**

**Why a postponed patient always receives a new number — amended 2026-10-05, v8.** The v6.2 rule was adopted because the vacated row had to keep its own `queue_number` (a cancelled appointment kept its number so nobody reused it, §11), and two live rows cannot hold one number. **That impossibility no longer exists:** under v8 the vacated row gives its number up and keeps only its key (§8.3.2), so keeping the old patient's number would now be technically possible. The rule is nevertheless **retained as an explicit choice**: a postponed patient always receives a new number, same day or different day, so the patient-facing behaviour is one rule and a number is never silently carried to a different position. The postponed patient is also **never handed back their own just-vacated place** — the never-earlier check of §11a.3 stays, and a postponement's re-booking never takes a vacated gap-insertion place (§8.3.2 item 6).

**Invariant 5 is not weakened by this.** The invariant forbids a number being replaced *silently* — a patient must never be shown a number that the system later changes underneath them. A postponement is an explicit, staff-confirmed action affecting exactly one patient (§11a.4), and the different-day case has always issued a new number, so the patient-facing behaviour is now consistent rather than conditional on a distinction they cannot see. **No other patient's number changes, ever.**

**Postponing a patient who was examined out of turn — v11.** *(Amendment 2026-10-05, v11. Nothing else in §11a changes.)* A patient whose place was released (§10, §8.3.2 item 12) and who is in the room can still be postponed. The appointment is cancelled in place as above — it already holds no number, and its place is already a vacated place — and a new appointment takes the new, later position with a **new** `queue_number`, as for every postponed patient.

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
- **A same-day postponement is placed by the same routes and confirmed by the same rules as a new booking (§8.4a, v7.5):** the typed or shift-derived time is kept exactly and located among the published appointments like a booking's (§8.3, v10), and any adjustment is confirmed first with `POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED`. The different-day half creates a booking and is governed by §7.7 and §8.4a directly, including the staff Advance-quota confirmation.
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

## 11b. Admin deletion of an appointment — approved v14

*(Approved 2026-10-06, v14. Applies to a System Admin acting in the admin panel only.)*

Deleting an appointment is **not** cancelling it. Cancellation, no-show and postponement (§11, §11a) are staff and patient operations that leave the row behind as a vacated place; an administrative deletion is a **data removal**: it removes the row and, with it, the place the row held. It exists so that an administrator can remove test data, a duplicate or a record entered in error, in a finished session or in a live one.

1. **Who, where, how.** Only a System Admin, only from the admin panel, only after typing the confirmation word, in one of two forms the administrator chooses: **recoverable** (the row is hidden and kept) or **permanent** (the row is erased). Clinic staff and patients have no such operation and no API endpoint exists for it. No actor is recorded on the appointment; the deletion leaves one operational log line with identifiers and counts only (§19).
2. **A finished session** (`completed` / `cancelled`). Plain data removal. It has no scheduling effect.
3. **A live session** (`open` / `paused`) — **the exception to §12.6 and §13.** The place the appointment held disappears:
   - a **canonical position** becomes an **unclaimed** map position again — the next booking may claim it, with that position's own number (§8.4);
   - a **gap-insertion** key ceases to exist;
   - **nobody is renumbered or re-keyed**; the `queue_number`, `sort_key`, `requested_slot_time` and `is_over_capacity` of every other appointment are untouched;
   - the **derived** Expected Time of the appointments behind it is recomputed on the next read and **may be earlier** than the time they were shown. Nothing is stored (§20.2 F5).
   The exception is limited to this administrative action. No cancellation, no-show, delay, override, postponement or release moves anyone earlier.
4. **The patient in the room is never deleted.** An appointment with status `in_progress` is skipped and reported: removing it would drop the room-busy floor (§12.2a) in the middle of a consultation and leave the session without its current patient.
5. **The clients are told.** After the deletion commits, the queue of every live session that lost a place is re-diffed and each appointment whose Expected Time changed is announced through the existing queue-recalculated event — the same path a booking or a cancellation uses (§12.5). Patients are **not** notified individually.
6. **The 3-per-gap cap (§8.5)** counts the keys that exist, so an administratively deleted insertion key stops counting. Cancelled, no-show, postponed-away and released rows still hold their key and still count.
7. **Capacity (§18).** The live `over_capacity_count` is recomputed from the remaining appointments; the immutable `visits.is_over_capacity` snapshot of every other appointment is untouched (§20.3 G2).
8. **Bulk deletion** (at most 200 appointments per request) lets the administrator choose the scope: **finished sessions only** — an appointment of a live session is **kept**, never silently skipped — or **all appointments**, which adds item 3 for the live ones. The result always states how many were deleted, how many of them were in live sessions, and how many were kept and why.
9. **The postponement records** that name a deleted appointment (`adjustment_affected_visits`) are removed with it. The notification ledger rows that name it keep existing in a recoverable deletion and lose only their reference in a permanent one.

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

where `p` is the position the key owns — a key that is not a multiple of the step owns none, and neither does a position past `C` — and `r` is the key's rank among the session's ordered keys, cancelled and no-show appointments included, each place counted once (§12.2a v8, §13).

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

> **Approved v7.5. §12.2–§12.4 superseded by a per-appointment cascading model.** The flat-`Δ` mechanism these three sections describe (§12.2's slip measurement feeding one session-wide scalar, applied uniformly to every remaining appointment) is replaced by the recurrence in the new §12.2a below. §12.2's own definitions of `assumed_end`/`actual_end`/`slip` are **retained** — they remain the vocabulary the recurrence uses — but the outcome of a slip is no longer "add to the one shared `Δ`"; it is "this specific appointment's own effective finish time, which the next rank's `start()` takes a `max()` against." Read §12.2a immediately after this section; §12.3 and §12.4 as originally written describe the superseded model and are retained below only so a reader holding a pre-v7 copy can see what changed and why (per this document's own convention of tombstoning removed mechanisms rather than deleting them silently, e.g. §7.3, §7.5).

### 12.2a The cascading recurrence — Approved v7.5

*(New in v7 — proposed. Replaces the flat-`Δ` propagation of §12.3–§12.4 with a recurrence local to each appointment's rank, so that only the actual chain of affected appointments shifts, by exactly the overrun amount, and a later appointment with enough natural slack absorbs the delay and stops the cascade — without any special-cased "does this one need to move" branch.)*

For appointment at rank `r` (1-indexed, the existing rank basis of §12.1a):

```
finish(r) = start(r) + D
start(r)  = max( nominal_slot_time(r),      // §12.1 — the position's own promised clock time; absent (no term) for a keyless rank — §12.1a
                  effective_finish(r − 1) )  // the cascading term, new in v7
```

**Corrected during implementation: no explicit "previously published" term is needed, and none is added.** An earlier draft of this section carried a third term, `previously_published_expected_time(r)`, to state the never-earlier rule (§12.6) explicitly inside the formula. It is withdrawn as redundant, for exactly the reason §12.4 already gives for the pre-v7 flat model: every term below is structurally non-decreasing for a fixed booking — `nominal_slot_time(r)` cannot decrease (a position never moves, `D` and the flat pause/resume delay are frozen or monotonic, and — since v9 — the start floor and every stored promised time are monotone too), and `effective_finish(r − 1)` cannot decrease either (`ended_at` is fixed once written, the live `now` term only grows, and `finish(r − 1)` cannot decrease by the same argument one rank earlier). A `max()` of non-decreasing terms is itself non-decreasing, by induction over every rank in turn — so no stored "last shown" value is needed, consistent with §20.2 F5.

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

- **§14.1 (emergency outside the primary queue).** The emergency's consumed time is modeled as extending `effective_finish` of whichever rank `k` immediately precedes the next normal rank — i.e., an anonymous, zero-rank interstitial episode inserted between rank `k` and `k+1` that simply pushes rank `k`'s `effective_finish` later by the emergency's duration. This composes correctly because `effective_finish` is already "whatever real time the room actually became free," independent of who occupied it — no separate rule is needed for "occupied by an emergency" versus "occupied by the queue's own next patient." *(Amended 2026-10-05, v11: this describes an emergency that is **not** a recorded appointment, unchanged. A recorded appointment examined out of turn is carried by the room-busy floor instead — see "The room-busy floor — v11", below.)*
- **§14.2 (pause/resume interruption) — kept as a flat, global term, not folded into per-rank cascading.** Justification, stated explicitly rather than defaulted: an interruption is clinic-wide dead time, not a property of any single appointment's own slip, so attributing it to one rank's `effective_finish` would misrepresent its cause. It is instead added uniformly to every rank's `nominal_slot_time` term: `nominal_slot_time(r) → nominal_slot_time(r) + Δ_pause`, where `Δ_pause` is the sum of completed interruption durations (`resumed_at − paused_at`, §14.2, unchanged) for the session so far. This preserves §14.2's existing semantics exactly (every appointment after an interruption moves later by its full duration, none moves earlier) while every other source of delay becomes per-rank. This is why `session_visits.accumulated_delay_seconds` is **not** fully retired — see §20.1 R11.
- **§12.3a (start delay) — the base case for rank 1.** *(Superseded by v9 — §12.3a: the earlier formula `max(actual_started_at, live pre-start value)` applied only before Start and was paired with a flat `Δ` on every rank.)* Since v9 the base case is the **virtual predecessor**: `effective_finish(0) = S + startFloor`, both before and after Start. `startFloor` is the live `floor(elapsed / 5) × 5` minutes before Start (`SessionDelayService::preStartDelayMinutes`) and the delay frozen at Start afterwards (`SessionDelayService::startFloorDelaySeconds()`, a pure function of the planned start and `actual_started_at`; it does not grow). It seeds `previousEffectiveFinish` before rank 1, so rank 1 takes `max(nominal(1), S + startFloor)` and the recurrence carries any lateness to the ranks it overlaps and no further.

**Compliance with what must remain true, verified:**
- **§12.6, never-earlier** — preserved structurally: `max()` against `previously_published_expected_time(r)` is retained as a term, unchanged in role and unchanged in effect.
- **§12.7 rule 1/3, no ties and minimum-`D` separation** — the `+D` step in `finish(r) = start(r) + D` preserves this for consecutive ranks by construction. For a gap-inserted key (rank-only, §12.1a's "no slot basis" case) and for a §8.3.1 append-past-the-map key (also rank-only), the same recurrence applies with the slot term simply absent — identical reasoning to today, unaffected by this change.
- **§12.7 rule 7/8, ordering authority** — this recurrence produces only a **derived time** from the existing rank/`sort_key` ordering; it never writes `sort_key`, never reorders, and must never be read as implying a re-ordering. Stated here as an explicit non-goal.
- **§18.3 (`is_over_capacity`, write-once) and §17 (idempotency/row-lock contract)** — untouched. This change is purely to Expected-Time derivation and does not touch capacity, ordering, or booking-creation locking.

**One rank per place — v8.** *(Amended 2026-10-05, v8.)* In the recurrence above, "rank" is a rank of **places**, not of rows. All rows sharing one `sort_key` form **one** rank:

- The **live occupant** (at most one, `v_sv_sk_uq` on `is_live`) supplies the rank's state — completed, `ended_at`, or in progress. *(Amended 2026-10-05, v11: the occupant is the row that **holds the place** — `holds_place`, §20.1 R16 — at most one per key. A row whose place was released is not the occupant: a released place is a hole until someone takes it, even while its former holder is still in the room.)*
- With **no live occupant** the rank is a **hole**: it consumes one `D` in the cascade, is not completed and is not in progress.
- The rank's baseline (`nominal_slot_time`) is the **maximum of the baselines of all rows on that key**, where a row's baseline is its `requested_slot_time` if set, otherwise the grid nominal plus the **interruption** `Δ` only for a canonical position *(Amended 2026-10-05, v9: the start delay is no longer part of this flat term — it is the start floor of §12.3a; a delayed route (c) booking carries its promised time in `requested_slot_time`, §12.2b)*. This guarantees that an occupant of a hole is never published earlier than the hole itself was.

Before v8 every row was a rank, so a place reused after a cancellation was counted two or three times and silently consumed twenty-plus minutes of "ghost" time (observed in a real session). **One-time deployment consequence:** a session that already contains several rows on one key will see its Expected Times become earlier **once**. This is a correction of the over-count, not a pull-forward feature (§21.17); deploy outside clinic hours.

**The start floor — v9.** *(Amendment 2026-10-05, v9.)* The delay a session accrues because its doctor has not started is the finish of a virtual rank-0 predecessor, not a term added to every rank's `nominal_slot_time`. The calculator's flat term is the interruption part only (§14.2): `SessionDelayService::interruptionDelaySeconds() = max(0, accumulated_delay_seconds − frozen start delay)`, and `0` before Start. A derived (non-literal) appointment therefore shows its nominal slot time plus interruptions; the start floor reaches it only through the cascade. See §12.3a.

**The room-busy floor — v11.** *(Amendment 2026-10-05, v11.)* A patient examined **out of turn** (§10) occupies the doctor but **no rank**: their place was released (§8.3.2 item 12), so the recurrence above cannot see their consultation, yet the doctor is not free until it ends. The cascade therefore takes a third term, derived on read and **never stored** (§20.2 F5):

```
start(r) = max( nominal_slot_time(r),
                effective_finish(r − 1),
                roomBusyUntil )          // third term: only for a rank with a waiting or in-room patient
```

where, over every consultation held by a patient examined out of turn (`ExpectedTimeCalculator::roomBusyUntil()`, `OutOfQueueConsultation`):

```
in progress :  end = max( started_at + D,  now )
finished    :  end = max( started_at + D,  ended_at )
roomBusyUntil = the latest such end            (none when there is no such consultation)
```

`D` is the session's snapshotted consultation duration (§12.1). A consultation that ends quickly still holds the room for a full `D`, so the waiting patients are never shown an earlier time than they were shown while it was running (§12.6).

**Occupied ranks only; holes only transmit.** The third term applies **only to a rank with a live occupant who has not finished** — waiting or in the room (`RankState::hasOpenOccupant`). It does **not** apply to a **hole**: a vacated or released place has nobody waiting, so it can neither be late nor held back; it only passes on the lateness that reaches it from the rank before it, and keeps its own `D`. Nor does it apply to a **completed** rank, whose recorded end restarts the chain. Consequences:

- Only appointments whose slot **overlaps** the consultation window are pushed, even if their own time has not yet "arrived": with `D = 15` and the doctor busy 09:20–09:35, an appointment at 09:30 is shown at 09:35.
- The push **chains** through consecutive ranks, holes included (each hole keeps its `D`); an **unclaimed position — a gap — absorbs it and stops the cascade**, and later appointments move only if the delay reaches them.
- The released patient publishes **no** Expected Time.

**Never earlier.** `roomBusyUntil` is non-decreasing: while the consultation runs it is `max(started_at + D, now)`, non-decreasing in `now`; once the consultation has ended it is constant. A `max()` of non-decreasing terms is non-decreasing (the §12.2a induction), so no published time can move earlier (§12.6) and nothing is stored.

**Known conservative limit.** In a fully packed queue the lateness also runs *through* the released place, which keeps holding one `D` until someone takes it (§8.3.2), so an appointment behind that place is published a little later than the doctor's real availability strictly requires. This is deliberate: published times are not stored (§20.2 F5), so the only way to guarantee the never-earlier rule is to let the released place keep passing lateness on. It is the price of the rule, not a defect.

**Worked example — the approved reference case.** `D = 15`, planned start 09:00, the session started on time, clock 09:20. The queue: p1 `completed` (ended 09:12); p2 `no_show` (a vacated place); p3 `booked` #3 (09:30); p4 `booked` #4 (09:45); p5 `booked` #5 (10:00); p6 never booked (an unclaimed position); p7 `booked` #7 (10:30); p8 `booked` #8 (10:45). Staff press "Examine now" on p5. p3 and p4 are waiting ahead of p5, so p5 goes **out of turn**: the doctor is busy 09:20–09:35, `roomBusyUntil = max(09:20 + 15, now) = 09:35`.

| appointment | before | after |
|---|---|---|
| p3 | 09:30 | **09:35** |
| p4 | 09:45 | **09:50** |
| p5 (the patient in the room) | 10:00 | none — `expected_time: null`, `queue_number: null`, `internal_queue_number: null` |
| p5's released place, for whoever books it | — | **10:05** |
| p7 (after the empty p6) | 10:30 | 10:30 — the unclaimed p6 absorbs the push |
| p8 | 10:45 | 10:45 |

The chain, rank by rank: p1 ended 09:12; p2's vacated place (a hole, no floor) starts at `max(09:15, 09:12) = 09:15` and holds until 09:30; p3 would start at 09:30 but the floor applies → **09:35–09:50**; p4 → `max(09:45, 09:50)` = **09:50–10:05**; p5's released place (a hole) → `max(10:00, 10:05)` = **10:05–10:20**; p6 has no rank; p7 → `max(10:30, 10:20)` = 10:30 — the cascade stops. If p6 **were** booked, the lateness would go on: p6 → 10:20, p7 → 10:35, p8 → 10:50 (the conservative limit above: with the released place dropped from the chain p6 would have been 10:15). A new no-time booking made at 09:20 takes the freed place — **number 5, key 5000, shown 10:05** — p2's vacated place is skipped because its cascaded time, 09:15, has elapsed (§8.3.2 item 4).

### 12.2b Requested-time baseline for directed and gap-inserted appointments — v7.2, approved 2026-09-21

*(New. Addresses a gap in §12.2a: the flat `Δ`-contributing components — the §12.3a pre-start seed and §14.2 resolved pause/resume durations — are, as specified there, added uniformly to `nominal_slot_time(r)` for every rank, including one created by an explicit staff-directed request after some of that `Δ` had already accrued. A staff member typing a literal clock time has no reason to expect it inflated by delay that predates their request. Companion document: `docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md`.)*

**For any appointment placed via an explicit requested clock time** *(Amended 2026-10-05, v10: an insertion's literal is always exactly the time typed — never shifted at creation; Decision B below is withdrawn)* — a directed slot claim (§8.4, route b) or a gap insertion (§8.5, route a), whether from a new booking or a same-day postponement — **its own `nominal_slot_time(r)` is the literal requested clock time itself**, used exactly as typed for both a directed slot claim and a gap insertion (which has no position, and so no grid, of its own — §12.1a). *(v7.5: a directed claim is no longer snapped to its position's grid time; the position itself is found on the delay-adjusted timeline, §8.4a.)* *(Superseded by v10 — §8.3: the position is no longer found on the delay-adjusted grid but by locating the typed time among the published appointments.)*

```
nominal_slot_time(r) = requested_slot_time(r)      // no Δ term, under any timing
```

**No portion of `Δ` — neither the pre-start seed nor any pause/resume interruption — is ever added to this term, regardless of when those events occurred relative to the appointment's creation.** There is no per-event timestamp comparison; there is only exclusion.

Every other appointment — every forward-search (route c) placement, which is every patient booking and the ordinary majority of staff bookings — has `nominal_slot_time(r) = S + (rank(r)-1) x D + Δ_int`, where `Δ_int` is the **interruption** delay only (§14.2). *(Superseded by v9 — §12.3a: this line previously read `… + Δ` with `Δ` including the §12.3a start delay. The start delay is now the start floor, and a route (c) booking made while the session was late keeps its promised time as a stored `requested_slot_time`, below.)*

`start(r) = max( nominal_slot_time(r), effective_finish(r-1) )` — **unchanged from §12.2a.** This is the sole mechanism by which delay — pre-existing or newly-occurring — reaches a directed/gap-inserted appointment after its creation: it is picked up only when the appointment immediately ahead of it in the queue is itself running, or projected to run, past the literal requested time.

**Persistence required:** a new `visits.requested_slot_time` column (nullable datetime), populated when the creating request carried an explicit `requestedTime`/`targetTime`, **and — since v9 — when a route (c) booking is made while the session carries delay (promised time, below)** (§20.1). This is an *input* to the derivation above, not a stored Expected Time — §20.2 F5 is not violated, the same way `plannedStart` and `D` are stored inputs to the same formula — and it is never read by placement, ordering, or capacity logic (§12.7 rule 9 is not violated).

**§12.6 (never-earlier) holds for a fixed booking after its creation**: its own `requested_slot_time` never changes once set — **except for the one narrow trigger added by the 2026-09-25 amendment at §6.3.2**, a strictly-future template-edit cascade shifting it by the session's own `start_time` delta — and `effective_finish(r-1)` remains non-decreasing per §12.2a's existing proof.

**`PostponementService::assertNotEarlier()` (§11a.3 rejection 1) is unchanged, and this is intentional.** It continues to compare a postponement's newly computed Expected Time against the affected visit's currently-published Expected Time, and rejects outright if the new value — computed under this section's rule — would be earlier. This is not a gap; it is §12.6 and §11a.3 doing their job: a patient's already-published promise is not weakened by this section excluding `Δ` from the *literal requested time itself*. A staff member postponing into a delayed session should expect this rejection whenever the literal time they type is earlier than the target patient's current promise, and must be shown that promised time to retry successfully — the exception payload already carries `published_expected_time` (`PostponeWouldMoveEarlierException::forVisit()`), and the staff-web postponement screen (`postpone.js`) now reads it explicitly on a `409 POSTPONE_WOULD_MOVE_EARLIER` response, the same way `dashboard.js` already does for `CURRENT_PATIENT_EXISTS`.

**Promised time for a delayed route (c) booking — v9, approved 2026-10-05.** *(Amendment 2026-10-05, v9.)* When a route (c) placement (no typed time) is made — a patient booking, a staff booking with no time, or a same-day postponement's new appointment — while the session carries delay `Δ > 0` (the live pre-start delay, or the delay frozen at Start plus interruptions), the time shown to the patient is `slot nominal + Δ`, and that value is **stored** as `visits.requested_slot_time`, after which it behaves exactly like a typed time: it is the rank's baseline with no `Δ` term added, and delay reaches it only through the cascade. It is an input, not a stored Expected Time (§20.2 F5 still holds). Implemented by `PositionClaimService::promisedTimeFor()`, called from `BookingService` and `PostponementService` (same-day move). It is **not** stored for: a booking made with no delay running (its slot time stays derived, so template start/duration changes are still followed), a gap insertion, a vacated insertion, an extra appointment past the map, or a directed claim (which keeps the typed time).

**Decision A (2026-09-21) — pre-Start live delay visibility. (Superseded by v9 — §12.3a.)** Decision A required that, while a session had **not** been started (`actual_started_at IS NULL`), every appointment's published Expected Time incorporate the session's **live**, growing pre-start delay (`SessionDelayService::preStartDelayMinutes()`, the 5-minute-floored value of §12.3a) as a flat term, moment by moment. That is **withdrawn**: a flat live term made an appointment slide before its time had come (shown 02:35, 02:45 at 02:26). Since v9 the live pre-start delay is the **start floor** (§12.3a) — a virtual predecessor, not a flat term — and a booking made while it runs keeps the time it was promised (above). The sub-points below are kept as history, each marked.

- *(Superseded by v9 — §12.3a.)* For an ordinary forward-search (route c) rank, pre-Start: `ExpectedTimeResolver::loadSessionState()` substituted `preStartDelayMinutes(plannedStart, now) x 60` for the flat `Δ` term. The resolver now supplies only the interruption part as the flat term (`SessionDelayService::interruptionDelaySeconds()`, `0` before Start), so a derived appointment shows its nominal slot time pre-Start.
- For a directed/gap-inserted rank, its own `nominal_slot_time` (the literal requested time, no Δ) must **not** change — and it does not. *(Retained and extended by v9 — §12.3a.)* The **virtual rank-0 predecessor** `effective_finish(0) = plannedStart + startFloor` seeds `cascadingStartTimes()`'s `previousEffectiveFinish` before rank 1, live before Start and — new in v9 — frozen at the delay recorded at Start afterwards (`SessionDelayService::startFloorDelaySeconds()`), so the floor now applies for the whole duty, not only pre-Start. It reaches every other rank only through the existing recurrence.
- §12.6 (never-earlier) still holds: the live pre-start floor is monotonic in `now`, the post-Start floor is frozen, and every promised time is a stored constant, so a later read cannot publish an earlier Expected Time than an earlier read did, for an ordinary rank, a promised one or a directed/gap-inserted one alike.

**Decision B (2026-09-21) — same-gap collision/spacing for gap-inserted literal times, resolving the companion document's Open Question 6. (Withdrawn by v10 — §8.3, §12.7; kept below as history.)**

> **Withdrawn by v10, 2026-10-05.** The cascade already separates consecutive ranks by at least `D` (§12.7 rules 1 and 3, §12.2a), so shifting an insertion's stored time at creation is unnecessary. An insertion's `requested_slot_time` is now always exactly the time typed, and `PositionClaimService::resolveGapInsertionTime()` and the adjustment `gap_collision_shift` no longer exist; where an insertion would land too close to another appointment, the placement is decided by locating the typed time among the published appointments (§8.3) and any resulting push comes from the cascade. Spec §12.7 rules 1 ("no ties") and 3 ("at least `D` apart") have no runtime enforcement anywhere in the code, and §12.2b's new `requested_slot_time` mechanism is the first place a gap-inserted rank can actually collide with, or land within less than `D` of, another appointment's Expected Time — up to 3 insertions are permitted in the same gap (§8.5), and nothing previously stopped two of them from being given identical or near-identical literal times.

- **Scoped to the same gap only** — the up-to-3 insertions between the same two originally-adjacent canonical positions (§8.5). A session-wide check was considered and rejected: it would make one gap's insertion depend on an unrelated appointment elsewhere in the session, which the existing `max()` cascade and staff judgment already handle adequately outside this narrow surface. No realistic session-wide collision risk was found that this narrower scope leaves uncovered.
- **Applied at creation time**, to the value that becomes `requested_slot_time` — never computed live on every read. `PositionClaimService::resolveGapInsertionTime()` (pure; takes the new request's literal time, the sibling times already stored for that gap, and `D`) shifts the new appointment's own baseline later, iteratively, until it clears every existing sibling in the gap by at least `D` — mirroring §12.7 rule 1's own stated remedy for a tie. An existing sibling's own time is never touched. This keeps the *derivation* (§20.2 F5) fully live and re-run on every read — only this one clock-time *input*, like the literal time itself, is a fixed, settled fact once a booking exists; computing the shift live on every read instead would mean an already-published Expected Time could move as *later* siblings are added to the same gap, which nothing else in this specification permits.
- **The §8.5 3-per-gap cap is unaffected** — Decision B changes only what Expected Time a gap insertion computes, never whether the insertion itself is permitted; the cap is enforced entirely upstream, in `PositionClaimService::insertIntoGapAfter()`'s own key arithmetic.

**Compliance with what must remain true, verified:** identical to §12.2a's own list — `Δ`/never-earlier, ordering authority, `is_over_capacity` write-once, and the idempotency/row-lock contract are all untouched; this section changes only which clock-time value certain ranks use as their own `nominal_slot_time` input, plus (Decision A, superseded by v9 — §12.3a) the flat `Δ` term supplied pre-Start and (Decision B, withdrawn by v10) that same input's placement relative to its own gap-mates.

### 12.3 Accumulating operational delay

> **Approved v7.5: superseded by §12.2a for ordinary consultation slip.** Retained below as the record of the pre-v7 model. Under v7, `Δ` in the sense below is **narrowed** to carry only the §14.2 pause/resume contribution and the §12.3a frozen pre-start seed — which since v9 acts as a floor, not a flat term (see §12.3a, §12.2a's "kept as a flat, global term" note and §20.1 R11) — ordinary per-consultation slip no longer accumulates into a single scalar; it is expressed per-rank by §12.2a's recurrence instead.

Operational delay `Δ` accumulates whenever a consultation finishes later than the schedule assumed:

```
Δ ← Δ + slip                (for each consultation finishing late)
Δ ← Δ + interruption_time   (for each external interruption, §14)
```

`Δ` is **monotonically non-decreasing** within a session. It is never reduced — not by a fast consultation, not by a cancellation, not by a no-show, and not by an unfilled gap. This monotonicity is what mechanically guarantees invariant 7.

A consultation that finishes *early* does not decrease `Δ` and does not pull anyone forward. At most, it means the next patient is seen at their already-published Expected Time rather than later.

### 12.3a Pre-start delay — the doctor has not arrived

*(New in v5. This is a third source of `Δ`, and the only one that operates before any consultation exists.)* *(Amended 2026-10-05, v9: it is still measured and displayed exactly as below, but it is applied as a **start floor** and as **promised times**, not as a flat term added to every appointment — see "The start floor and promised times — v9" at the end of this section.)*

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

**Freezing at Start.** When staff successfully start the session (§7.6), the pre-start delay is **frozen at the floor value last displayed** and is recorded as the session's initial `Δ` (`accumulated_delay_seconds`) — **since v9 as the start floor, not as a flat term** (see the end of this section):

```
Δ_initial = floor( (actual_started_at − Planned Start) in whole minutes / 5 ) × 5
Δ         ← Δ_initial
```

Thereafter `Δ` grows only through §12.3's ordinary sources (since v9, interruptions only, §14.2). The pre-start component is contributed **exactly once** and is never re-derived.

**Worked example — the approved reference case.** Planned Start `09:00`.

| Moment | Patient is shown | `Δ` |
|---|---|---|
| 09:00 | Doctor has not started. Delay 0. | — (not started) |
| 09:04 | Doctor has not started. Delay 0. | — |
| 09:05 | Doctor has not started. Delay 5. | — |
| 09:07 — staff press **Start** | Session started. | **`Δ = 5`** |

`Δ` is **5**, not 7. The frozen value is the floor step the patient was last shown, so no published Expected Time jumps at the instant of starting. The residual 2 minutes is not discarded — it surfaces naturally as slip on the first consultation via §12.2, so it is neither lost nor double-counted.

**Rejected alternative, recorded so it is not reintroduced.** Freezing `Δ` at the *exact* elapsed interval (7 minutes) was considered and **not** adopted: it would move every published Expected Time at the moment of starting, for no gain the slip mechanism does not already provide. Resetting `Δ` to zero at Start was also considered and **rejected outright** — it would move published times *earlier*, violating §12.6.

**The start floor and promised times — v9.** *(Amendment 2026-10-05, v9 — supersedes the flat propagation of the pre-start and frozen start delay, "Decision A" of §12.2b included.)* The measurement above is unchanged. What changes is how it reaches Expected Time:

1. **A booking keeps the time it was promised.** When a route (c) placement is made while the session carries `Δ > 0`, the time shown is `slot nominal + Δ` and it is stored as `visits.requested_slot_time` (§12.2b, §20.1 R14). Later growth of the delay does not move it; only the cascade can (an overlap with a predecessor), exactly as for a typed time.
2. **The start delay is a floor.** It is the finish of a **virtual predecessor**: `effective_finish(0) = S + startFloor`. The first appointment cannot begin before it; the §12.2a cascade carries the lateness to whichever appointments it overlaps and no further; an appointment whose own time is still ahead keeps it until the clock reaches it; a gap between appointments absorbs it. Before Start, `startFloor` is the live `floor(elapsed / 5) × 5` minutes (`SessionDelayService::preStartDelayMinutes`). After Start it is the delay frozen at Start (`SessionDelayService::startFloorDelaySeconds()`, a pure function of the planned start and `actual_started_at`) and it does not grow, so nothing published jumps at the instant of Start (§7.6).
3. **Only interruptions stay flat.** `accumulated_delay_seconds` keeps its meaning (the delay frozen at Start plus completed pause/resume intervals, §14.2), so the banner, `delay_minutes`, notifications and the API are unchanged. The calculator's flat `Δ` term is the interruption part only: `interruptionDelaySeconds() = max(0, accumulated − frozen start delay)`, and `0` before Start. A derived appointment therefore shows its nominal slot time plus interruptions, not nominal plus start delay.

**Unchanged by v9:** typed-time mapping onto the delay-adjusted timeline (§8.4a; *superseded by v10 — §8.3: typed times are now located among the published appointments*), the forward search judging an unclaimed slot by `nominal + Δ` (v8.1), the Start action and its idempotency (§7.6), the banner and its 5-minute tick, capacity, channels, numbering, vacated places and the 3-per-gap cap.

**Worked example — the approved reference case.** Planned `09:00`, `D = 10`, session not started.

| Moment | Event / what is shown |
|---|---|
| 09:16 (`Δ = 15`) | A patient books with no time: slot 2 (nominal 09:10) is taken and **promised 09:25**, stored as `requested_slot_time`. A second booking takes slot 3, **promised 09:35**. |
| 09:26 (`Δ = 25`) | The floor is 09:25. Shown: **09:25** and **09:35** — unchanged (before v9: 09:35 and 09:45). |
| 09:31 (`Δ = 30`) | The floor is 09:30, so the first shows **09:30**; the second shows **09:40**, because it starts when the first finishes. |
| any moment | An appointment booked earlier with no delay for slot 8 (nominal 10:10) stays **10:10** throughout: nothing was stored and the floor does not reach it. |

No time moves earlier as the clock advances: the floor and every promised time are monotone (§12.6).

### 12.4 Propagation to later appointments

> **Approved v7.5: superseded by §12.2a.** The flat propagation below (`initial_expected_time + Δ`, uniform across every remaining appointment) is replaced by §12.2a's per-rank recurrence. The monotonicity reasoning in this section (both inputs to the `max()` are non-decreasing, so the `max()` is structural rather than requiring stored state) **still holds** under v7 — §12.2a's compliance notes restate why — and the "no `published_expected_time` column" conclusion is unchanged (§20.2 F5 stands). Retained below as the record of the pre-v7 model.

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
5. **The session is started** — the Pre-Start Delay is frozen (§12.3a, §7.6) and, since v9, becomes the fixed start floor. *(New in v5.)* While the session remains unstarted, the pre-start delay is derived on read and needs no trigger; this trigger fires once, at the transition.
6. **A patient is examined out of turn** (§10) — the doctor is held by a consultation that occupies no rank, and the appointments it overlaps are pushed later through the room-busy floor (§12.2a). *(New in v11.)*

**No double-counting.** *(Superseded by v11 for a patient who is a recorded appointment — see below. An emergency treated outside the queue and not recorded as an appointment is unchanged, §14.1.)* An out-of-turn consultation is **not** recalculated twice. It does not trigger its own immediate recalculation pass; its effect is absorbed through the **next normal completion** via the actual-end-time path in §12.2. There is one delay pipeline, not two.

**Out-of-turn consultation of a recorded appointment — v11.** *(Amendment 2026-10-05, v11.)* A patient examined out of turn (§10) is a recorded appointment, and their consultation is reflected **immediately** in the Expected Time of the appointments it overlaps, through the room-busy floor of §12.2a — not through the next normal completion. It is still counted **once**: the floor is the only mechanism that carries it, and when the consultation ends the floor simply stops growing. After commit, the staff and patient streams receive one `session.queue_recalculated` listing every appointment whose Expected Time moved, the examined appointment excluded (it publishes none).

### 12.6 The never-earlier rule

**Expected Time may remain unchanged or move later. It must never move earlier, and it must never pull an appointment forward.**

This holds for every trigger and every event without exception, including: a cancellation, a no-show, an unfilled operational gap, a run of unusually fast consultations, a patient consulted out of turn, and a session that has passed its planned end. A patient who has been told a time will never be told an earlier one.

**Amendment 2026-09-24 — template edits may move Expected Time earlier for strictly future sessions only.** This is the sole exception to §12.6. When the 2026-09-24 template-edit cascade in §6.3.2 touches an already-materialized session whose `session_date` is strictly later than today in the clinic's timezone, the affected future appointments may receive earlier or later derived Expected Times from the updated snapshot. This exception does not apply to today's session and does not ask whether today's session has started or has bookings; today is outside the cascade entirely. The implementation must centralize that strict-future-date test and route every earlier-movement allowance through it.

**Reaffirmed 2026-10-05, v8.** Vacated places introduce no earlier movement: a vacated place still reserves one `D` (§8.3.2, §12.2a), and reusing it changes no other appointment's time. The single exception is the one-time deployment correction of the per-row over-count described in §12.2a ("One rank per place") and §21.17, which removes an error rather than pulling anyone forward.

**Reaffirmed 2026-10-05, v9.** The start floor grows only with the clock before Start and is frozen after it; every promised time is a stored constant; the flat interruption term only grows. A `max()` of non-decreasing terms is non-decreasing, so no time moves earlier as the clock advances and nothing pulls an appointment forward. v9 stores no Expected Time (§20.2 F5), and it introduces no earlier movement at deployment because no existing appointment is migrated (§20.1 R14).

**Reaffirmed 2026-10-05, v11.** The room-busy floor is non-decreasing (§12.2a), the released place keeps reserving its `D`, and nothing pulls an appointment forward: examining a patient out of turn can only push the appointments it overlaps **later**, and the examined patient publishes no time at all. v11 stores no Expected Time (§20.2 F5) and migrates no existing appointment (§20.1 R16).

**Exception, 2026-10-06, v14.** The administrative deletion of an appointment of a live session (§11b) removes its place; the appointments behind it are recomputed on the next read and **may be earlier** than the time they were shown. This is the second and last exception to §12.6 and it is bounded: it applies to that one administrator action only, it stores no Expected Time (§20.2 F5), and the clients are informed through the queue-recalculated event (§11b item 5). Every other trigger keeps §12.6 exactly as written.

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
3. **Expected Times must be separated** by at least the clinic-configured average consultation duration `D`, or by whatever the approved time-distribution logic (§6.3) computes for that position — whichever governs the appointment in question. Two consecutive Expected Times may never be closer together than this. *(Amended 2026-10-05, v10: this separation is delivered by the cascade — `start(r) = max(nominal, effective_finish(r−1))`, with every rank holding at least `D`, §12.2a — and no longer by shifting an insertion's stored time at creation; Decision B, §12.2b, is withdrawn.)*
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

The temptation is real — an idle gap after a cancellation looks like waste, and pulling the next patient forward looks like efficiency. It is forbidden. A patient who has been told 11:20 and arrives at 11:10 must not find their turn was taken at 10:50. The only way a patient is seen earlier than published is an explicit staff decision about a patient physically present (§10), which changes no times and no numbers for anyone else. *(Amended 2026-10-05, v11: it changes no **number** for anyone else, and the only change it can make to anyone else's time is **later** — the examined patient's consultation holds the doctor, §12.2a. The patient examined gives up their own place and number, §10.)*

*(Amended 2026-10-06, v14: the one exception is the administrative deletion of an appointment of a live queue (§11b). It is an explicit administrator action, announced to the clients, and never a side effect of any other event — a cancellation, a no-show, an unfilled gap or a fast consultation still advances nobody.)*

Mechanically, this is enforced by two properties: `Δ` never decreases (§12.3), and propagation takes a `max` against the previously published value (§12.4).

*(Reaffirmed 2026-10-05, v8: a vacated place keeps reserving its consultation time, so a cancellation, no-show or postponement still advances nobody. The only earlier movement v8 can cause is the one-time deployment correction of §21.17.)* *(Reaffirmed 2026-10-05, v9: the start floor and every promised time are monotone, so the late doctor's delay can never be undone for a published time either — §12.3a.)* *(Reaffirmed 2026-10-05, v11: the room-busy floor only ever pushes later, so a patient examined out of turn is seen earlier than published while nobody else is pulled forward — §12.2a.)*

---

## 14. Emergency and Clinic-Interruption Behavior

### 14.1 Emergency patient treated outside the primary queue

When a patient outside the primary queue is treated:
- The consultation consumes real time, which becomes delay for everyone behind.
- That delay reaches later appointments through the **next normal completion** (§12.2), not through an immediate second recalculation (§12.5). *(Amended 2026-10-05, v11: this describes an emergency treated outside the queue and **not recorded** as an appointment, which is unchanged. A patient who **is** a recorded appointment and is examined out of turn is reflected immediately, through the room-busy floor — §12.2a, §12.5.)*
- No existing `queue_number` changes. No one is renumbered or reordered.

> **Approved v7.5.** Under §12.2a's cascading model, this is expressed precisely as: the emergency consultation extends `effective_finish` of whichever rank immediately precedes the next normal rank, exactly as an ordinary in-queue consultation's own overrun would. See §12.2a's reconciliation note.

### 14.2 External interruption that stops consultations

*(Revised again 2026-08-22 — this reverses the prior revision on the same date, which required manual entry. See the change-log note in §22 for why.)* When consultations stop for a period — an emergency outside the clinic, or any external cause — the interruption is bounded by two events the clinic employee already performs deliberately: pressing **pause**, and later pressing **resume** (§7 of `STAFF_API_DOCS.md`'s session lifecycle). **The interruption's duration is computed automatically as the elapsed time between the pause action and the resume action.** This is not an estimate or an inference from unrelated appointment data — it is a direct measurement of two explicit, staff-initiated timestamps that already exist as operational events, not a number typed in by the employee and not a guess derived from the general delay-detection mechanism in §12.2.

- The computed duration is applied as a delay to the affected appointment and to all subsequent Expected Times: `Δ ← Δ + interruption_time` (§12.3), where `interruption_time = resumed_at − paused_at`.
- **Every completed interruption contributes exactly once to the accumulated delay applied to subsequent Expected Times.** It is added at the point the interruption is recorded as complete (i.e., at resume), and never re-applied.
- Every appointment after the interruption moves later by that duration. None moves earlier.
- **The interruption does not change queue numbers or reorder patients.** The queue's order and every assigned number are untouched. An interruption delays the session; it does not reorganize it.
- This mechanism is deliberately **separate from and does not overlap with** the general slip-based delay detection in §12.2. §12.2 detects delay from consultations finishing later than assumed; this section detects delay from a session-wide pause. The two are independent sources feeding the same accumulator `Δ` (§12.3), not alternative ways of computing the same thing — an interruption's duration is not additionally inferred a second time from the slip of whichever consultation follows it.

**Persistence — resolved in v5.** The two source timestamps are recorded on the existing `session_adjustments` table: a pause writes a row with `action = 'pause'` and `occurred_at`, and the matching resume sets `resolved_at` on that same row. The duration is `resolved_at − occurred_at`, derived on demand and never stored as a separate value. No `paused_at`/`resumed_at` columns are added to the session. See §20.

> **Approved v7.5.** This mechanism, and its write to `Δ` (`session_visits.accumulated_delay_seconds`), is **retained as-is** under §12.2a's cascading model — it remains the one source that still adds a flat, session-wide term (applied to every rank's `nominal_slot_time`), rather than being expressed per-rank like ordinary consultation slip. See §12.2a's explicit justification for keeping this source flat, and §20.1 R11. *(Amendment 2026-10-05, v9: interruptions are now the **only** flat delay. The delay a session accrues before and at Start is a floor and promised times, not a flat term — §12.3a — so `interruption_delay = max(0, accumulated_delay_seconds − frozen start delay)`, and it is `0` before Start.)*

> **Resume through "Examine now" — v11.** *(Amendment 2026-10-05, v11.)* A paused session can also be resumed by the confirmed activation inside "Examine now" (§7.6). It resumes exactly as the Resume action does — back to `open`, the open pause adjustment resolved and the interruption added to the delay **exactly once** (paused 09:10, now 09:20 → +600 seconds) — but it does not admit the first waiting patient; the patient the employee named is examined instead. A paused session that was never started cannot be activated this way: it must first be resumed through the ordinary controls.

---

## 15. Session Continuation After the Planned End, and Completion Timing

The session **continues until all its appointments are complete**, even after the planned end time has passed.

- The planned end is a reference, never a deadline **for running long**.
- Nothing auto-cancels or auto-closes a session for passing it, and no booking is refused merely because it has passed.
- **No warning is required** for exceeding the planned end. A "past planned end" indicator is informational only and blocks nothing.

The operational controls are simply: how many appointments the day allows, and how many are actually booked.

*(Clarified in v7.5.)* The Advance-window rule of §7.7 does not make the planned end a deadline. It constrains only where an **Advance** position may *start* (before the planned end); it never stops a session from running past that end, never refuses a Daily booking for being late in the day, and never limits staff beyond a confirmation.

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

**Chosen place (v12).** The place a staff booking names (`slot_key`) is part of the request the key covers: the same key with the same body returns the original booking, the same key with a different `slot_key` is a different payload and answers `409 Conflict`. A refused chosen place (`SLOT_NO_LONGER_AVAILABLE`) stores nothing, so the client may retry with a fresh choice.

Idempotency is required in addition to, not instead of, transactional safety: booking creation must also be race-safe against concurrent requests for the same session (invariant 14).

**Concurrency rule, approved in v5.** Booking creation and session start each acquire a **row lock on the session** as the first act inside their transaction, held until commit. Every capacity count, position claim, and `is_over_capacity` evaluation is performed *inside* that lock; a count read before acquiring it is worthless. This is what guarantees that two patients competing for the last position cannot both succeed, and that `actual_started_at` is written exactly once. The unique constraint on `(session, internal key, active)` is a database-level backstop against a logic regression, not the primary mechanism — a constraint violation surfaces as a server error rather than a clean refusal, so it must never be the thing relied upon. *(Amended 2026-10-05, v11: "Examine now" (§10) takes the same lock — the session first, then the visit — so that no booking can take a place while it is being released.)*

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

**Releasing a place does not free a seat — v11.** *(Clarification 2026-10-05, v11.)* A patient examined out of turn (§10) keeps counting: the appointment is a non-cancelled row, so it stays among the active booked visits, and `over_capacity_count` (§18.2) and `visits.is_over_capacity` (§18.3) are untouched. Unlike a cancellation, releasing a place frees no capacity: a new booking into the freed place is **+1**; on a full session a **patient** booking is refused and a **staff** booking is warned and proceeds only on explicit confirmation (§18.4), exactly as for any booking.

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
| 1 | `visits.queue_number` must be **nullable**, to represent a booking awaiting call-time assignment, and a vacated appointment that has given its number up (v8). | §5 |
| 2 | `visits` carries an integer **internal ordering key** (`sort_key`), unique per active booking within a session, wide enough that positions in steps of 1000 cannot overflow. *(Scoping amended by R10 and R16: unique per booking that **holds its place**.)* | §8.2 |
| 3 | `visits.attendee_name_normalized`, always populated, with the session unique constraint re-scoped to include it. | §4.1 |
| 4 | An **idempotency key store**, unique on `(key, endpoint, clinic, actor type, actor id)`, holding a request hash and the original response, with expiry and pruning. | §17 |
| 5 | Pause and resume timestamps on `session_adjustments` (`action = 'pause'`, `occurred_at`, `resolved_at`). | §14.2 |
| 6 | **`actual_started_at`** on the session — nullable; null means not started. | §7.6 |
| 7 | **Accumulated delay** on the session, seeded by the frozen Pre-Start Delay (a floor since v9, §12.3a) and grown by slip and interruption. | §12.3, §12.3a |
| 8 | **Consultation duration snapshot** on the session, so `D` cannot shift mid-session. | §12.1 |
| 9 | `visits.is_over_capacity` — retained, written exactly once at creation, never updated thereafter. | §18.3 |
| R10 | *(Approved v7.5.)* **`v_sv_sk_uq` re-scoped** from `(session_visit_id, sort_key, is_active)` to `(session_visit_id, sort_key, is_live)`, and **`is_live`'s generated-column definition widened** from `IF(deleted_at IS NULL AND status <> 'cancelled', 1, NULL)` to also exclude `no_show` — so a `cancelled`, `no_show`, or same-day-postponed-away (cancelled-in-place) visit no longer blocks a live replacement from claiming its exact `sort_key`. *(Amended 2026-10-05, v11: the index is now scoped to `holds_place` — R16. `is_live` and its widened definition stay and keep scoping `v_sv_cp_an_uq`.)* | §8.3 (v7 amendment) |
| R11 | *(Approved v7.5.)* **`session_visits.accumulated_delay_seconds`'s meaning is narrowed**, with no DDL change: it carries only the §14.2 pause/resume contribution and the §12.3a frozen pre-start seed — a total that the banner and API keep reporting. *(Amended 2026-10-05, v9: the flat term the calculator adds is only the interruption part, `max(0, accumulated − frozen start delay)`; the frozen start delay acts as a floor, §12.3a.)* Ordinary per-consultation slip is computed on read from `visits.started_at`/`ended_at` via §12.2a and is no longer written into this column. | §12.2a |
| R12 | **v7.2, approved; narrowly amended v7.4 (2026-09-25).** `visits.requested_slot_time` — nullable `datetime`, populated only when the creating request carried an explicit `requestedTime`/`targetTime` (a directed slot claim or a gap insertion; **since v9 also the promised time of a forward-search (route c) booking made while the session carried delay, §12.2b** — never a delay-free forward-search booking). An *input* to Expected-Time derivation, not a stored Expected Time (§20.2 F5 is not violated), and never read by placement, ordering, or capacity logic (§12.7 rule 9). Immutable once set, with exactly one narrow exception: a strictly-future template-edit cascade (§6.3.2) shifts it by the session's own `start_time` delta. | §12.2b |
| R13 | **v8, approved 2026-10-05 — no DDL.** No new column and no new index. A data rule: a vacated appointment (status moved to `cancelled` or `no_show`, including a same-day-postponed-away source) has `queue_number` set to NULL; this is enforced by the `Visit` model on any save that moves the status to those values. One **data migration** nulls `queue_number` on existing `cancelled`/`no_show` rows (irreversible — take a backup first). `v_sv_qn_uq` stays scoped to `is_active` (NULLs are allowed); `v_sv_sk_uq` stays scoped to `is_live` (R10). | §8.3.2 |
| R14 | **v9, approved 2026-10-05 — no DDL.** No new column and no new index. `visits.requested_slot_time` (R12) additionally holds a **promised time** for a route (c) booking or same-day postponement made while the session carried delay `Δ > 0` (`slot nominal + Δ`, §12.2b); it remains an input, never an Expected Time, and stays immutable except for the template-cascade shift. **No backfill and no data migration:** appointments already stored keep no promised time and are shown from their slot time under the v9 rules (see the deployment consequence in §21.18). | §12.2b, §12.3a |
| R15 | **v10, approved 2026-10-05 — no DDL, no data migration.** No new column and no new index. `visits.requested_slot_time` (R12) of a typed-time booking or insertion is always exactly the time typed (Decision B's creation-time shift is withdrawn); it is still never read by placement, ordering or capacity logic, and stays immutable except for the template-cascade shift. A rank's window is derived on read from the cascade; **nothing is stored** (§20.2 F5, F6 stand). **Existing rows are untouched:** insertions already stored keep the time they were given. | §8.3, §12.2b |
| R16 | **v11, approved 2026-10-05 — DDL, no data migration.** (a) **`visits.place_released_at`** — nullable `datetime`, set once when a patient is examined **out of turn** (§10). It is never set from a request body (the column is not mass-assignable), and the `Visit` model clears `queue_number` whenever it is set, as for a cancelled or no-show visit (R13). It is a fact about one appointment — not a status, and not an Expected Time (§20.2 F5). (b) **`visits.holds_place`** — a **STORED generated** column: 1 when `deleted_at IS NULL AND status NOT IN ('cancelled', 'no_show') AND place_released_at IS NULL`, otherwise NULL. (c) **`v_sv_sk_uq` is re-scoped** from `(session_visit_id, sort_key, is_live)` (R10) to `(session_visit_id, sort_key, holds_place)`, so the next occupant of a released place can share its key while a key still has at most one occupant at a time. `is_live` is **unchanged** and still scopes `v_sv_cp_an_uq` (§4.1): the patient in the room keeps blocking a duplicate of themselves. `v_sv_qn_uq` is unchanged (R13, §20.3 G5). Existing rows have `place_released_at = NULL`, so nothing is backfilled. **Rollback caveat:** `down()` cannot run once a released place has a new occupant (two rows would share one key, which the previous index rejects); roll back only while no place has been released, or after resolving those rows by hand. Migration `2026_10_05_000002_add_place_released_at_to_visits_table.php`. | §8.3.2, §10 |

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

**F5 and v9.** *(Amendment 2026-10-05, v9.)* A promised time is stored in `requested_slot_time` as an *input*, the same way a typed time is, so F5 is not violated: the Expected Time derived from it is still computed on every read from the stored baseline, the start floor and the cascade, and no column holds a published Expected Time.

**F5, F2 and v11.** *(Amendment 2026-10-05, v11.)* Nothing in v11 stores an Expected Time or a session-level flag. `roomBusyUntil` is derived on every read from the examined appointments' `started_at` / `ended_at` and `D`, like every other term of the cascade; `visits.place_released_at` is an input fact about one appointment (and `holds_place` is generated from it), not a published time; and there is no session-level "someone was examined out of turn" marker or counter. F1–F8 stand.

### 20.3 Governance constraints on existing columns

| # | Constraint |
|---|---|
| G1 | Once a session holds any active booking, its **Total Appointment Capacity and Advance Quota are immutable**. Changing either would shift the placement map and renumber patients (§6.3.2). |
| G4 | **Total Appointment Capacity is mandatory.** `max_patients` is `NOT NULL` with a default on both `schedule_templates` and `session_visits`. An unlimited session has no placement map (§6.3.2), so the state is removed rather than special-cased, and no layer may reintroduce it by allowing a null. *(Added in v6.)* |
| G2 | `visits.is_over_capacity` is **write-once**. No update path, no admin edit, no backfill, no repair job may alter it after creation (§18.3). |
| G3 | The session's consultation-duration snapshot is **write-once** for the same reason (§12.1). |
| G5 | *(Approved v7.5; amended 2026-10-05, v8.)* **`v_sv_qn_uq` (the `queue_number` uniqueness constraint) must NOT be re-scoped to `is_live`.** It stays scoped to `is_active`; NULLs are allowed. Uniqueness holds under v8 because a vacated visit's number is **released (set NULL) when it is vacated** and reissued only to the place's next occupant — a `cancelled`/`no_show`/postponed-away visit no longer holds a number at all, so it can never collide with the live occupant's. (Before v8 the vacated visit kept exclusive, permanent claim to its number, which is why the constraint was not re-scoped.) A future editor must not "fix" `v_sv_qn_uq` into consistency with the re-scoped `v_sv_sk_uq` — the two constraints are deliberately scoped differently. *(Amended 2026-10-05, v11: `v_sv_sk_uq` is now scoped to `holds_place` — G6 — and is still different from `v_sv_qn_uq`; uniqueness of numbers holds for the same reason as under v8, because a released row's number is cleared when its place is released.)* |
| G6 | *(Approved v11.)* **A key may be shared by a released row and its next occupant, never by two rows that hold the place.** `v_sv_sk_uq` is scoped to `holds_place` (R16); it must not be re-scoped back to `is_live` or `is_active`, which would stop a released place from being reoccupied, nor widened beyond `holds_place`, which would let two rows occupy one place. `is_live` keeps scoping `v_sv_cp_an_uq`; `v_sv_qn_uq` keeps its `is_active` scope (G5). The `sort_key` of a released row is **never rewritten or cleared** — it is the memory of the place, and the §8.5 cap counts every key ever issued — and a released row **never regains** a `queue_number`. |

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
- Staff route (c), with no time given, always resolves to the first unclaimed slot **at or after the current moment** — never one whose *published* time (its slot plus the session's delay Δ, §8.4a) has already passed. *(Amended v8.1: previously the undelayed nominal time.)* Example: planned 02:00, `D = 10`, now 02:16, Δ = 15 — slot 2 (nominal 02:10, published 02:25) is taken, not slot 3 (published 02:35).
- A typed time already before `now` is refused (`REQUESTED_TIME_IN_PAST`); a typed time before the effective start is refused (`REQUESTED_TIME_BEFORE_SESSION_START`); a typed time at or after the end of the duty's positions yields no place and the forward search decides, with confirmation (§8.3, §8.4a). *(Amended 2026-10-05, v10; the earlier text — route (b) on an elapsed slot falls back to route (c) — had been superseded since v6.4.)*
- A gap insertion (§8.5, route a) changes no existing number or key, though it may shift later Expected Times.
- A 4th gap-insertion request between the same two neighbours is rejected with a clear error; the first 3 succeed.
- A slot claim is never rejected by the 3-per-gap cap — only Daily Capacity bounds it (for a Daily-labelled or unfilled Advance-labelled slot).
- With a 1000-wide internal-key gap and the 3-per-gap cap, no gap ever exhausts its key space — no rebalance mechanism exists or is invoked.
- A same-day-cancellation gap-fill routes on the replacement's own merits: a typed time inside the vacated place's window takes that place (its key, and its number if it has one), and a typed time elsewhere is a fresh gap insertion or slot claim *(amended 2026-10-05, v10; before it a typed time never reused the cancelled visit's key)*; a no-time booking may occupy the vacated place at the identical key (§8.3.2, v8).
- A cancelled or no-show appointment **loses its number** (*amended 2026-10-05, v8 — previously "retains their number"*); the sequence legitimately has gaps until the place is reused (§8.3.2, §21.17).
- Every status transition, including `deferred` and "consult this patient now", leaves all numbers untouched. *(Amended 2026-10-05, v11: except that "Examine now" on a patient who goes ahead of others releases **that patient's own** number — §21.20. No other number changes.)*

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
- An out-of-turn consultation triggers no immediate recalculation, and its cost appears via the next normal completion — counted once, never twice. *(Superseded by v11 for a recorded appointment examined out of turn: it is reflected at once through the room-busy floor — §12.2a, §12.5, §21.20 — and still counted once.)*
- Sorting is never performed on Expected Time.
- **No two appointments ever share an Expected Time**, including immediately after a staff-directed insertion.
- Consecutive Expected Times are never closer together than the governing consultation duration.
- A recalculation never changes queue order, `queue_number`, or the internal ordering key — only the derived time values.

> **Approved v7.5. New scenarios for the §12.2a cascading model, folded into this same monotonicity suite rather than tested in isolation** (consistent with how §21.12's postponement scenarios are already folded in here):
> - **Ordinary cascade:** a consultation's slip propagates to the immediately following claimed appointment when that appointment's own nominal slot is earlier than the new `effective_finish` — reproduce the §12.2a worked example's first row exactly.
> - **Full absorption by a natural gap:** a later appointment whose own nominal slot already exceeds the incoming `effective_finish` does not move, and nothing after it moves either — reproduce the worked example's second and third rows exactly, including the "cascade fully absorbed two steps later" case.
> - **Delay large enough to reach a non-consecutive appointment:** a slip large enough that `effective_finish` still exceeds a nominal slot two or more naturally-slack positions ahead reaches exactly that far, with no explicit "how far" branch in the implementation — property-test across a range of slip sizes and gap widths.
> - **Live in-progress overrun before completion:** reading Expected Time for the rank after the current `in_progress` visit, while that visit is still running past its own `finish()`, reflects the live `now`-based term (§12.2a case 2) without waiting for completion — and stops reflecting it (freezing to the real `ended_at`) the instant the visit actually completes.
> - **Interaction with a gap-inserted key:** a gap-inserted appointment (rank-only, no slot term) still participates in the cascade correctly as both a predecessor and a successor rank.
> - **Interaction with the §8.3.1 append-past-the-map case:** an appended key (rank-only) is likewise a correct participant in both directions.
> - **Interaction with pause/resume:** an interruption's flat contribution (§14.2, unchanged) composes correctly with the per-rank cascade — assert the two sources are additive and neither masks the other.

### 21.5 Late patients and out-of-turn consultation
- A late patient keeps their number, is internally represented as `deferred`, and is not auto-moved or auto-marked no-show. *(While they wait; examined out of turn they release it — §21.20.)*
- The Staff API exposes `deferred` directly; the Patient API exposes a safe representation (e.g. "late"), never the raw internal term.
- "Consult this patient now" changes status only — no number, no internal key, nobody else affected. *(Amended 2026-10-05, v11: true for a patient who is next in line — S1, §21.20. For a patient who goes ahead of others it releases that patient's own place and number and holds the doctor — S2, §21.20 — and still changes no other number or key.)*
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
- *(v11.)* Starting or resuming through the confirmed activation of "Examine now" is covered by §21.20 (S6–S8, S10); the plain Start action above is unchanged.

### 21.11 Pre-start delay
*(New in v5.)*
- Floor steps: elapsed `0, 4, 5, 9, 10, 14, 15` minutes → reported `0, 0, 5, 5, 10, 10, 15`.
- The reported delay never decreases while the session remains unstarted.
- Nothing is written to the database while the session is unstarted — the value is derived on read.
- The frozen delay contributes to `Δ` **exactly once**; it is never re-derived after Start. *(Since v9 it acts as the start floor, not a flat term — §21.18.)*
- The residual sub-step remainder is not discarded twice and not double-counted — it surfaces once, as slip on the first consultation (§12.2).

### 21.12 Postponement (§11a)
*(New in v6.)*

**Single patient**
- A postponed patient receives a **new** `queue_number` in both cases, assigned by the destination session's normal rules — same-day included *(amended 2026-09-12; v6 kept the number for a same-day move)*.
- The appointment they leave behind is **cancelled in place** and keeps its internal key only — it gives up its `queue_number` *(amended 2026-10-05, v8)* — so the place still reserves its consultation time and nobody behind it advances.
- A postponement whose new position is located (among the published appointments, §8.3 — v10) between or inside placed appointments with no unclaimed position there is a **gap insertion** and **is** subject to the 3-per-gap cap; a 4th between the same two neighbours is rejected.
- A postponement whose new position is located where an unclaimed position lies is a **slot claim** and is **not** capped.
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

### 21.15 Vacated-slot reuse for route (c) (§8.3, §11) — Approved v7.5

*(New in v7; approved in v7.5.)*
- A no-time-specified booking (route c, patient or staff) claims a vacated position — `cancelled`, `no_show`, or same-day-postponed-away source — when it is the earliest available candidate, ahead of any position past the map.
- The claiming booking receives the **identical `sort_key`** the vacated position held and, for a canonical position, **that position's number** (*amended 2026-10-05, v8 — previously a fresh number*), plus its ordinary Expected Time.
- The vacated visit's own row — its `status`, `sort_key` and `requested_slot_time` — is **unchanged** after the new booking is created (*amended 2026-10-05, v8*); its `queue_number` is NULL, released when it was vacated. Assert this by re-reading the vacated row.
- Route (a) gap insertion and route (b) staff-directed-time claims are **not** affected — assert a gap insertion never lands on a vacated key, and a staff-directed time naming a vacated slot's clock time still routes exactly as before this amendment (or per §8.4a if drift applies).
- §7.7/§18 gating is unaffected: a Daily booking still cannot claim a vacated Advance-labelled or Daily-labelled slot before the Daily window opens, and capacity is evaluated under the session lock exactly as for any other route (c) booking.
- A `no_show` visit's attendee name becomes available for a fresh same-account, same-session booking (the named side effect of widening `is_live`, §4.1) — assert this explicitly, since it is a new, deliberate behavior change beyond the position-reuse itself.
- `v_sv_qn_uq` still prevents two active visits from sharing a `queue_number`; a vacated visit holds no number, so the reusing booking never collides with it (§20.3 G5, amended v8).

### 21.16 Typed times, confirmation, start anchor, Advance window and quota (§7.7, §8.4a) — approved v7.5
- A typed time is kept exactly: typed 09:50 stores `requested_slot_time = 09:50`, not 09:45, and publishes 09:50.
- In a session running an hour late, a typed time is located among the appointments as published *(Superseded by v10 — §8.3, §21.19: previously it landed on the position whose delay-adjusted slot contains it)*, and its Expected Time equals the typed time at creation; a delay that occurs afterwards moves it later like every other appointment, never earlier.
- With no delay, behaviour is identical to the planned grid.
- A time already before `now` is refused with `REQUESTED_TIME_IN_PAST`; a time before the planned start of an unstarted duty, or at or before `actual_started_at` of a started one, is refused with `REQUESTED_TIME_BEFORE_SESSION_START`. Nothing is created in either case.
- A typed time outside the duty's positions returns `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `moved_to_next_available` (or `extra_appointment_on_duty` when nothing is free), the exact `placement_time`, and creates nothing; confirming with the echoed time creates the booking at exactly that placement.
- A confirmation whose echoed time no longer matches the placement recomputed under lock is asked again, not honoured.
- *(Superseded by v10 — §8.3, §21.19: `gap_collision_shift` no longer exists.)* A typed time inside a live appointment's window returns `placed_after_overlap` with the exact `placement_time`, in the clinic timezone, before anything is created.
- A staff Advance booking starting at or after the planned end returns `outside_advance_window`; a staff Daily booking at the same time does not. A patient's Advance booking cannot take such a position and is refused with nothing created; an Advance position that starts before the planned end and runs past it is allowed.
- A staff Advance booking at the quota returns `ADVANCE_QUOTA_CONFIRMATION_REQUIRED` with the quota, the Advance count now and after, and Daily Capacity now and after; confirmed, it is `advance`, counts in `A`, and does not set `is_over_capacity`. A patient at the quota is refused.
- A same-day postponement to a time that needs an adjustment returns `POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` and changes nothing.
- The 3-per-gap cap keeps counting vacated insertions: after one of three is cancelled, a further insertion into that gap is still refused.
- §8.5 step 4's automatic later-shifting of neighbours is unaffected.

### 21.17 Vacated places (§8.3.2, §12.2a) — Approved v8

*(New 2026-10-05, v8.)*
- **A hole reserves `D`.** After a cancellation, no-show or same-day postponement, the vacated place still consumes one consultation duration in the cascade; every appointment behind it keeps its Expected Time exactly (§12.6, §13).
- **No earlier movement.** Include vacated places in the §21.4 monotonicity property test: no affected appointment's Expected Time decreases, and reusing a place changes no other appointment's time, number or key. The sole exception is the one-time deployment correction below.
- **Reuse takes the position number.** A no-time booking that reuses a vacated canonical position gets `queue_number = position` and the identical `sort_key`; the vacated row keeps its status, key and `requested_slot_time` and has `queue_number = NULL`.
- **A vacated appointment loses its number** on any save that moves it to `cancelled` or `no_show` (including a same-day postponement's source), asserted at the model level; no other patient's number changes.
- **A vacated gap-insertion place is staff-only and unnumbered.** A staff no-time booking may take it (same key, no `queue_number`); a patient booking never does, and a postponement's re-booking never does. Taking it consumes no 3-per-gap cap, and the cap still counts every key ever issued in the gap.
- **Elapsed-by-cascade skip.** A vacated place whose cascaded Expected Time is before now is skipped by the forward search; in a backed-up (delayed) queue the test uses the cascaded time, not the undelayed grid time, so places are not wrongly skipped.
- **Elapsed unclaimed slot, delay-adjusted (v8.1).** An unclaimed slot is skipped only when its slot on the delay-adjusted timeline (`nominal + Δ`) is before now. Assert: planned 09:00, `D = 10`, clock 09:16 (Δ = 15, session not started) — the first no-time booking takes position 2 and is published at 09:25 (not position 3 at 09:35); with no delay the result is unchanged. *(Since v9 that booking also keeps 09:25 as its stored promised time — §21.18.)*
- **Ghost rows counted once.** A place reused after a cancellation (several rows on one `sort_key`) is exactly one rank in the cascade; its occupant is never published earlier than the hole was (baseline = the maximum over the key's rows).
- **Vacated places beyond the map** are reused by the staff append path before a new extra position is opened.
- **Postponement.** The same-day source is vacated (loses its number, keeps its key as a hole); the new row takes a new position and a new number; the postponed patient is not handed back their own just-vacated place.
- **Channel and capacity unchanged.** A Daily-labelled hole is not takeable by a patient Daily booking before the window opens; capacity and `is_over_capacity` are evaluated as for any booking.
- **Cancellation locks the session first** — assert the session row lock is taken before the visit is modified, so a concurrent booking cannot take a place while it is being vacated.
- **Data migration.** Existing `cancelled`/`no_show` rows have `queue_number` NULL after migration; `v_sv_qn_uq` and `v_sv_sk_uq` are unchanged.
- **One-time deployment consequence.** Sessions that already contain several rows on one key see Expected Times become earlier once (correction of the over-count). Deploy outside clinic hours.

### 21.18 Promised times and the start floor (§12.3a, §12.2b) — Approved v9

*(New 2026-10-05, v9.)*
- **Reference case.** Planned 09:00, `D = 10`, not started. At 09:16 (`Δ = 15`) a first no-time booking takes slot 2 and shows 09:25; a second takes slot 3 and shows 09:35; each stores that value as `requested_slot_time`. At 09:26 (`Δ = 25`) they show **09:25 and 09:35** (before v9: 09:35 and 09:45). At 09:31 (`Δ = 30`, floor 09:30) they show **09:30 and 09:40**.
- **No push before the time arrives.** An appointment whose own (stored or derived) time is still ahead of the floor keeps it as the clock advances; assert two reads, before and after a 5-minute step, return the same time for it.
- **Floor after Start.** Started at 09:07, the frozen delay is 5 and the floor is 09:05; it does not grow after Start, and the Expected Times published an instant before and after Start are identical (§7.6 continuity). The first appointment never starts before the floor; the cascade carries lateness only to the appointments it overlaps.
- **Interruption stays flat.** A completed pause/resume adds its full duration to every derived appointment (`interruptionDelaySeconds()`), composes additively with the floor, and is `0` before Start. `accumulated_delay_seconds`, `delay_minutes` and the banner report the same totals as before v9.
- **Derived bookings untouched.** A booking made with no delay running stores no `requested_slot_time`, so it still follows a template start or duration change and is not moved by the start delay except through the cascade (an appointment for slot 8 booked with no delay stays 10:10 in the reference case).
- **What stores nothing.** A gap insertion, a vacated insertion, an extra appointment past the map and a directed claim do not receive a promised time (a directed claim keeps the typed time); a same-day postponement's new appointment does, under the same rule as a booking.
- **Monotone.** Include the floor and promised times in the §21.4 property test: across reads at increasing times (before Start, at Start, after Start, with interruptions), no appointment's Expected Time decreases; no earlier movement is introduced.
- **Unchanged.** Typed-time mapping (§8.4a), the v8.1 forward-search test, Start action and idempotency, capacity, channels, numbering, vacated places and the 3-per-gap cap behave as before.
- **No migration.** No data migration or backfill (§20.1 R14). *Deployment consequence:* appointments already in the database keep no promised time and are shown from their slot time under the new rules, so a session already running late at deployment may show some of them **earlier** than before; this is accepted by the product owner. Deploy outside clinic hours where possible.

### 21.19 Typed times are located among the published appointments (§8.3, §8.4a, §8.5) — Approved v10

*(New 2026-10-05, v10.)*
- **The real case.** Typed 03:30; published windows: slot 6 `03:20–03:30`, slot 7 pushed to start `03:40`. 03:30 is free time between them (a window's finish is free time) and no unclaimed position lies between keys 6000 and 7000 → an **insertion at key 6500, published at exactly 03:30**, slot 7 untouched at 03:40, no confirmation. (Before v10: key 7500, published 03:50 — twenty minutes later than typed.)
- **Inside a live appointment.** Typed 03:25 (inside slot 6's window) → an insertion at key 6500 published at 03:30, preceded by `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with the adjustment `placed_after_overlap` and `placement_time` = `max(T, finish of the rank ahead)`. Nothing is created before confirmation; the confirmation is bound to the outcome shown and recomputed under the session lock (§8.4a).
- **Half-open windows.** `T` exactly at a rank's start is inside that window (confirmation required); `T` exactly at its finish is free time (none).
- **Free-time exactness.** In free time between two ranks (or before the first / after the last) the booking is placed as typed, with no confirmation, published exactly at `T` unless the next rank starts before `T + D`, in which case that rank is pushed later as for any insertion. Its `requested_slot_time` is `T` literal and is never shifted at creation.
- **Unclaimed position preferred.** An unclaimed map position lying strictly between the neighbour keys is claimed (route b: its key and number, `requested_slot_time` = `T`) before any insertion is made. With several: the one whose own window (`nominal + Δ`) holds `T`; else the nearest to `T`; else, at equal distance, the earliest. Assert no insertion key is issued and the 3-per-gap cap is not consumed. Vacated positions are ranks (neighbours), never "between".
- **Vacated place taken.** `T` inside a vacated numbered place's window → the booking takes its key and its number. A vacated gap-insertion place → staff only, unnumbered; a patient, or a postponed patient (new number, §11a.1), never takes it and is treated as for a live appointment (placed right after it).
- **Queued insertion order.** Two walk-ins typed for the same time keep their arrival order (the second goes after the first). A numbered appointment behind is not skipped: it is pushed later (§8.5 step 4); nobody is renumbered or re-keyed.
- **Cap.** At most 3 keys ever issued per gap, vacated insertions included; a 4th is refused as before and nothing is created or placed elsewhere.
- **Outside the duty.** `T` at or after `SessionPlacement::endsAt` (the positions and everything queued on them have run out) yields no place: the forward search decides, with `moved_to_next_available` or `extra_appointment_on_duty`, unchanged from v7.5. The refusals `REQUESTED_TIME_IN_PAST` and `REQUESTED_TIME_BEFORE_SESSION_START` are unchanged.
- **Advance window.** For a typed placement, a directed claim included, the §7.7 check is judged by the typed time.
- **Adjustments.** The set returned in `details.adjustments` is exactly `moved_to_next_available`, `extra_appointment_on_duty`, `placed_after_overlap`, `outside_advance_window`; `gap_collision_shift` is absent everywhere (code, API, docs).
- **Postponement.** A same-day typed target and a group shift use the same placement; the never-earlier rejection (§11a.3) is unchanged.
- **No earlier movement.** Include in the §21.4 property test: no appointment's Expected Time decreases, and no number or key changes for anyone else.
- **No schema change and no data migration** (§20.1 R15): existing rows are untouched.
- **Unchanged.** A booking with no typed time (forward search, v8.1, the promised times of v9), capacity, idempotency, numbering, vacated places (§8.3.2) and the template-cascade shift of `requested_slot_time` behave as before.

### 21.20 Examine now out of turn, the room-busy floor and confirmed activation (§10, §8.3.2, §12.2a, §7.6) — Approved v11

*(New 2026-10-05, v11.)* Golden scenarios shared by the web and the mobile client — every rule is server-side, so both must behave identically. The expected values are verified by automated tests (`backend/tests/Feature/Visits/ExamineNowOutOfTurnTest.php`, `ExamineNowSessionActivationTest.php`, `ReleasedPlaceTest.php`, `backend/tests/Unit/Services/Scheduling/RoomBusyFloorTest.php`). The **reference case** of §12.2a (`D = 15`, planned start 09:00, started on time, clock 09:20; p1 `completed` ended 09:12, p2 `no_show`, p3 #3, p4 #4, p5 #5, p6 never booked, p7 #7, p8 #8) is the base of S1–S5.

- **S1 — In turn.** p1 `completed`, p2 `no_show`, and "Examine now" is pressed on p3 at 09:20 → `200`; p3 stays `#3`, key 3000, `place_released_at` null; nobody else changes.
- **S2 — Out of turn.** The reference case: "Examine now" on p5 (p3 and p4 wait ahead) → p5 is `in_progress` with `queue_number`, `internal_queue_number` and `expected_time` all null and `place_released_at` set — the same appointment `id`; p3 shows **09:35**, p4 **09:50**, p7 stays **10:30**, p8 **10:45**; p5's released place shows 10:05 for whoever books it.
- **S3 — Packed.** As S2 but p6 is booked → p6 **10:20**, p7 **10:35**, p8 **10:50** (the push chains on; the conservative limit of §12.2a).
- **S4 — Reuse.** After S2 a staff booking with no time is created with **`queue_number` 5, key 5000, expected 10:05**; the patient in the room stays number-less; p2's vacated place was skipped because its cascaded time (09:15) has elapsed.
- **S5 — Capacity.** S2 leaves the booked count unchanged (7: releasing a place frees no seat, §18.2); S4 makes it 8; with `max_patients = 7` the booking of S4 answers `409 OVER_CAPACITY_CONFIRMATION_REQUIRED` (a patient would be refused outright). `is_over_capacity` is untouched.
- **S6 — Not started.** Planned 09:00, now 09:20, p1 and p2 booked: "Examine now" on p2 → `409 SESSION_ACTIVATION_REQUIRED` (`required_action = "start"`); resent with `confirm_session_activation: true` → `200`; `actual_started_at` is set, `accumulated_delay_seconds` is **1200**, p1 is still `booked` (nobody is auto-admitted) and p2 is `in_progress` — out of turn, so its number is null.
- **S7 — Too early.** Planned 09:00, now 08:30 → `422 VALIDATION_FAILED` (naming the planned start) with or without the flag; nothing changes (§7.6 is absolute).
- **S8 — Paused, a patient in the room.** Paused 09:10, now 09:20, C in the room, "Examine now" on Y → `409 SESSION_ACTIVATION_REQUIRED` (`required_action = "resume"`, `current_patient` = C); with only `confirm_session_activation` → `409 CURRENT_PATIENT_EXISTS` and the session is still paused; with both flags → `200`, the session is `open`, `accumulated_delay_seconds` grows by **600**, C is `completed` (`ended_at` set) and Y is `in_progress`.
- **S9 — No way back.** `PATCH …/visits/{visit}/status` with `deferred` on the released patient → `409 INVALID_STATUS_TRANSITION` with `details.reason = "place_released"`. `no_show` and `completed` still work.
- **S10 — Closed day.** A `completed` or `cancelled` session → `409 SESSION_NOT_ACTIVE` even with every flag; so is a session that is paused and was never started.

Further acceptance points:

- **Out of turn is judged on the key alone.** Never `queue_number`, never Expected Time (§12.7); a `deferred` patient who is first in line is in turn. A numberless insertion examined in turn keeps its place and may still be moved to `deferred`.
- **Check order.** The visit's eligibility (`INVALID_STATUS_TRANSITION`), then the session state, then the current patient. Nothing is written by a request that asks for a confirmation or is refused, and a refused request publishes nothing.
- **Same appointment.** The released patient is the same row — same `id`, history and realtime stream — and moves `in_progress` → `completed` like anyone else; `queue_number` stays NULL for life, also once `completed`. Auto-advance after a completion never picks a released row.
- **Staff list.** `GET …/sessions/{id}/visits` lists released rows **after** everyone who has a position and reports `internal_queue_number: null` for them (the row still carries the old key, which the next booking may share); `queue_number` is null for an unnumbered insertion, a vacated row and a released patient.
- **Patient surface.** No new patient-API field. An appointment examined out of turn becomes `in_progress` with `queue_number: null` and `expected_time: null` (same `id`); the patient sees "you are now with the doctor" and never "Queue number will be assigned when you are called" for an `in_progress` or `completed` visit. Patients pushed later receive only the existing `session.queue_recalculated` entry for their own visit.
- **Realtime after commit.** `session.lifecycle_changed` (`started` or `resumed`, only when activation happened), `visit.changed` `status_changed` for the examined visit and for the ended current patient, and one `session.queue_recalculated` listing every appointment whose time moved, the examined visit excluded.
- **Authorization and validation.** `VisitPolicy::examineNow`; with `confirm_session_activation` the caller must also pass `SessionVisitPolicy::start` and `::resume`. Another clinic's staff → `403` and nothing is started. A non-boolean flag → `422`.
- **Monotone.** Include the release, the floor and the activation in the §21.4 property test: across reads at increasing times no appointment's Expected Time decreases, and no other number or key changes.
- **Reach of the floor.** The floor chains through holes and is absorbed by an unclaimed position (S2 versus S3); the conservative limit of §12.2a is asserted by the tests, not hidden.
- **Schema (§20.1 R16).** `place_released_at` and `holds_place` exist; `v_sv_sk_uq` is scoped to `holds_place`; `is_live`, `v_sv_cp_an_uq` and `v_sv_qn_uq` are unchanged; no Expected Time and no session-level flag exists (§20.2 F5, F2). Rolling back is possible only while no place has been released.
- **Unchanged.** Booking, placement and typed times (§8.3–§8.5), capacity and `is_over_capacity` (§18), the plain Start and Resume actions (including their auto-admission), the intake controls (pause and resume), postponement (§11a), idempotency and the session row lock (§17).

### 21.21 Choosing a place from the offered list (§8.3 route (c′), §8.4, §9, §17) — Approved v12

*(New 2026-10-06, v12.)* Golden scenarios shared by the web and the mobile client; the same numbers appear in `docs/MOBILE_STAFF_AVAILABLE_SLOTS.md` §9 and are asserted by `backend/tests/Feature/Booking/AvailableSlotsEndpointTest.php`, `StaffBookingChosenSlotTest.php` and `backend/tests/Unit/Services/Scheduling/AvailablePlacesTest.php`.

**The reference session.** Today, 09:00–12:00, `D = 10`, `max_patients` 18, Advance quota 0, started on time at 09:00, clock 09:20, Daily window open. p1 `completed` (ended 09:09) · p2 `cancelled` · p3 `in_progress` (since 09:20) · p4 `booked` · p5 `cancelled` · p6 `booked` · p7 never booked · p8 `booked` · p9–p18 never booked. Published times: p3 09:20, p4 09:30, p6 09:50, p8 10:10.

- **The list.** Three entries, each only a key and a time: **5000 → 09:40** (p5's vacated place), **7000 → 10:00** (the first empty slot), **9000 → 10:20** (the end of the queue); the earliest (5000) is the default. p2's place (09:10) has passed and is not offered; positions 10–18 are neither the first empty slot nor the end.
- **Default equals automatic.** A booking with neither `slot_key` nor `requested_time` takes 5000: `queue_number` 5, expected 09:40.
- **Each kind.** `slot_key` 5000 → number 5, 09:40; 7000 → number 7, 10:00 (p8 stays 10:10); 9000 → number 9, 10:20. Nobody is renumbered and nobody moves earlier. A place the list did not show (10000) is still bookable while it is offered.
- **Listed time equals published time.** For every listed place — also in a queue pushed by a patient in the room (§12.2a) and in a session that has not started and is running late (§12.3a) — the `expected_time` of the created booking equals the time that was listed.
- **A place that is gone.** A key that a live visit holds, whose time has passed, that is not a place, or that is past every position → `409 SLOT_NO_LONGER_AVAILABLE`, nothing created. A place taken between the list and the booking → the same, and the fresh list moves on (7000, 9000). A key from another session is judged by the route's session only.
- **Exclusive inputs.** `slot_key` with `requested_time` → `422`; a malformed key → `422`; a patient cannot send `slot_key`.
- **Label rule.** On the current day a staff booking classified `advance` (window not yet open) is offered position 1 whatever its label and keeps `booking_channel: advance`; on a future day an Advance booking is offered only Advance-labelled places.
- **Vacated insertion place.** Offered like any other time; booking it yields `queue_number: null`, issues no new key and uses none of the 3-per-gap cap.
- **Confirmations.** A place that would exceed capacity → `OVER_CAPACITY_CONFIRMATION_REQUIRED` (a place released by an out-of-turn examination frees no seat); an Advance booking past the quota → `ADVANCE_QUOTA_CONFIRMATION_REQUIRED`; an Advance place starting at or after the planned end → `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `outside_advance_window`; a chosen extra appointment → the same with `extra_appointment_on_duty`.
- **Idempotency.** The same key and body returns the original booking; the same key with another `slot_key` → `409 CONFLICT`.
- **Authorization.** Both roles of the clinic; another clinic → `403`; no token or a patient token → `401`. The list contains no patient data and changes nothing. A session that takes no bookings (paused, completed, cancelled) → `409 SESSION_NOT_ACTIVE`; a past date → `422`.
- **Unchanged.** Typed times and the automatic placement, postponement, patient booking, the cascade and every invariant of §3.

### 21.23 Admin deletion of an appointment (§11b) — Approved v14

| # | Scenario | Expected |
|---|---|---|
| A1 | Delete an appointment of a `completed` / `cancelled` session, in either form | Removed; no other appointment changes; nothing is announced |
| A2 | Delete a live canonical appointment | Its position and number are free for the next booking; nobody is renumbered or re-keyed |
| A3 | Delete a live gap insertion that pushed the appointments behind it | Those appointments recompute **earlier** (the exception); exactly one queue-recalculated event lists only the ones that changed |
| A4 | Delete an `in_progress` appointment | Refused and reported; nothing is removed |
| A5 | Delete an appointment, then count the gap's keys | The deleted insertion key is not counted; a cancelled one still is |
| A6 | Delete a live appointment | `is_over_capacity`, `queue_number`, `sort_key`, `requested_slot_time` of every other appointment are unchanged; `over_capacity_count` is recomputed |
| A7 | Bulk, scope *finished sessions only*, mixed selection | The finished ones are deleted, the live ones kept, and the report counts both with the reason |
| A8 | Bulk, scope *all appointments*, mixed selection | Everything except the patient in the room is deleted; the report counts live ones separately |
| A9 | More than 200 appointments, or none | Refused, nothing deleted |
| A10 | A clinic employee or a patient attempts it | Denied; no endpoint exists |
| A11 | The deletion fails halfway | Nothing is deleted and nothing is announced |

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
| **v14** | **2026-10-06** | **Admin deletion of an appointment — approved and implemented (§11b, §12.6, §13, §8.5, §21.23).** A System Admin can delete appointments, clinics, doctors, specializations, staff accounts and working-hour entries from the admin panel (typed confirmation; recoverable or permanent). Deleting a clinic or doctor removes everything that belongs to it. Deleting an appointment of a **finished** session is plain data. Deleting an appointment of a **live** session is a **data removal, not a cancellation**: its place disappears, nobody is renumbered or re-keyed, and the derived Expected Time of those behind it may recompute **earlier** — the second and last, bounded exception to the never-earlier rule (§12.6, §13), available to the administrator alone and announced through the existing queue-recalculated event. The patient in the room is never deleted; a deleted insertion key stops counting toward the 3-per-gap cap (§8.5); capacity is recomputed and every other `is_over_capacity` is untouched. **No schema change and nothing stored.** v13 is reserved by the patient-booking-stop proposal and is not yet written here. |
| **v12** | **2026-10-06** | **A staff booking may choose a place from the offered list — approved and implemented (§8.3 route (c′), §8.4, §8.4a, §9, §17, §21.21).** An employee adding a patient could only leave the time empty (the first free place was then taken silently) or type a clock time. v12 adds a read-only list of the times a booking can take — the **first empty slot**, **every vacated place** still ahead and the **end of the queue** — shown as times only, and an optional `slot_key` that names one of them. It is route (c) with the employee choosing among its candidates: same predicate, same key and number, no cap; the place is rechecked under the session lock and a gone place is refused (`SLOT_NO_LONGER_AVAILABLE`). On a future day the list is judged by the booking's channel (Advance spreading kept); on the current day every remaining place is offered. The classification is never changed; a chosen extra appointment keeps its confirmation. **No schema change and nothing stored.** |
| **v11** | **2026-10-05** | **"Examine now" out of turn, the room-busy floor and confirmed session activation — approved and implemented (§3 invariants 5, 10, 15, 20, §5, §7.6, §8.3.2, §10, §11, §11a.1, §12.2a, §12.5, §12.6, §13, §14, §18.2, §20.1 R16, §20.3 G6, §21.20).** "Consult this patient now" (§10) was status-only for every patient, so a patient examined ahead of others still waiting kept their number and place, the delay their consultation caused reached the patients behind only when it completed (§12.5 "No double-counting"), and on a session that was not running the employee first had to Start or Resume — which admitted the first waiting patient, not the one chosen. v11: (1) **out of turn releases the place** — judged on the internal key alone (some other `booked`/`deferred`/`called` appointment has a smaller `sort_key`), the examined patient stays the same appointment row but gives up their `queue_number` and publishes no Expected Time; their place is a **vacated place** (§8.3.2 item 12: still reserves one `D`, still counts toward the 3-per-gap cap, reusable by the next booking — a numbered canonical place hands its own number to its next occupant, a released gap-insertion place is staff-only and unnumbered); a patient who is simply next is unchanged (status-only); the released patient **cannot go back to waiting** (`409 INVALID_STATUS_TRANSITION`, `reason = "place_released"`); (2) **the room-busy floor** (§12.2a): the patient in the room occupies the doctor but no rank, so the cascade takes a third term `roomBusyUntil` (in progress: `max(started_at + D, now)`; finished: `max(started_at + D, ended_at)`) for ranks with a waiting or in-room patient only — holes only transmit, an unclaimed position absorbs the push, never earlier because every term is non-decreasing, with a documented conservative limit in a fully packed queue; §12.5 "No double-counting" and the §14.1 "next normal completion" sentence are **superseded for a recorded appointment**, unchanged for an unrecorded emergency; (3) **confirmed session activation** (§7.6, §14.2): a session that is not running makes "Examine now" answer `409 SESSION_ACTIVATION_REQUIRED` (`start` or `resume`); confirming (`confirm_session_activation`) starts or resumes it **without admitting the first waiting patient**, refused before the planned start as Start is, no actor, idempotent, the interruption accounted exactly once; (4) capacity is unchanged — a released place frees no seat (§18.2); (5) the **pause and resume intake controls** on the staff home page are not a rule change. `ExamineNowService` replaces `VisitStatusService::examineNow()`. **Schema (§20.1 R16, §20.3 G6):** `visits.place_released_at`, the generated `visits.holds_place`, and `v_sv_sk_uq` re-scoped to `(session_visit_id, sort_key, holds_place)`; no data migration; `down()` only while no place has been released. **Unchanged:** booking and placement, the invariants for every other patient, capacity and `is_over_capacity`, idempotency, the session row lock, the plain Start and Resume actions, postponement (a postponed in-room patient is cancelled in place and re-booked with a new number as ever). New acceptance suite §21.20 (scenarios S1–S10); `docs/OPERATIONAL_MODEL_EXAMINE_NOW.md` §12 carries the operational detail. |
| **v10** | **2026-10-05** | **Typed times are located among the published appointments — approved and implemented (§8.3, §8.4a, §8.5, §12.2b, §12.7, §20.1 R15, §21.19).** A staff-typed clock time was mapped onto the planned grid on the delay-adjusted timeline (`S + (p − 1) × D + Δ`, §8.4a D1) to a position, and if that position was claimed the booking became a gap insertion after its occupant. The times on screen come from the cascade (§12.2a) and routinely differ from the grid (a queue pushed by an overrunning patient, promised times, the start floor), so a time that looked free could map to a claimed position: the booking became an unnumbered insertion behind an appointment and was published far later than typed (real case: typed 03:30, published 03:50). v10: (1) the typed time is **located among the appointments as published** — every rank, live or vacated, holds a half-open window `[published start, effective finish)` (`ExpectedTimeCalculator::cascadingTimeline`, `SessionPlacement::locate`); (2) inside a **vacated place's** window the booking takes that place (its key, and its number if it has one; a vacated insertion is staff-only and never taken by a patient or a postponed patient); (3) inside a **live appointment's** window it goes **right after it, never in front**, and after live insertions already queued behind it, after a confirmation (new adjustment `placed_after_overlap`, `placement_time` = `max(T, finish of the rank ahead)`); (4) in **free time** between two ranks it goes between them as typed, with no confirmation; (5) an **unclaimed map position strictly between the neighbours is claimed first** (route b; several: the one whose `nominal + Δ` window holds `T`, else the nearest, else the earliest), and only when there is none is the booking an **insertion** (route a: midpoint key, 3-per-gap cap unchanged); (6) a time before the planned start or at or after `SessionPlacement::endsAt` yields no place and the forward search decides, unchanged from v7.5; (7) **Decision B (§12.2b, `resolveGapInsertionTime`, `gap_collision_shift`) is withdrawn** — the cascade separates consecutive ranks by `D` (§12.7), and an insertion's `requested_slot_time` is always exactly the time typed; the adjustments are now `moved_to_next_available`, `extra_appointment_on_duty`, `placed_after_overlap`, `outside_advance_window`; (8) the Advance-window check (§7.7) is judged by the typed time. **Unchanged:** a booking with no typed time (forward search, v8.1, v9 promised times), the start-anchor and past-time refusals, numbering, the invariants, capacity, idempotency, the template-cascade shift of `requested_slot_time`; postponement uses the same placement with its never-earlier rejection. `SessionPlacement::positionAt` is removed. **No schema change and no data migration** (existing rows untouched). Worked example: windows slot 6 `03:20–03:30`, slot 7 pushed to `03:40`; typed 03:30 → insertion at key 6500 published at exactly 03:30, slot 7 untouched (before: key 7500, published 03:50); typed 03:25 → insertion at 6500 published at 03:30 with a `placed_after_overlap` confirmation. |
| **v9** | **2026-10-05** | **Promised times and the start floor — approved and implemented (§12.3a, §12.2b, §12.2a, §7.6, §14.2, §20.1 R14, §21.18).** The delay a session accrues while its doctor has not started (§12.3a, "Decision A" of 2026-09-21) was added flat to every appointment's Expected Time, so an appointment shown at 02:35 slid to 02:45 at 02:26 although its time had not come, and at Start the frozen delay was added flat to everyone. v9: (1) a route (c) booking or same-day postponement made while the session carries `Δ > 0` keeps the time it was promised, `slot nominal + Δ`, stored as `requested_slot_time` (`PositionClaimService::promisedTimeFor()`); (2) the start delay is the finish of a **virtual predecessor** (`effective_finish(0) = S + startFloor`; live before Start, frozen after) — a floor, not a flat term (`SessionDelayService::startFloorDelaySeconds()`); (3) only interruptions stay flat (`interruptionDelaySeconds() = max(0, accumulated − frozen start delay)`). `accumulated_delay_seconds`, the banner, `delay_minutes`, notifications and the API are unchanged. v8.1 (forward search judged by the delay-adjusted time) **stays** and builds on this. No DDL; **no migration** — stored appointments keep no promised time and may show earlier than before at deployment (accepted). Decision A of §12.2b is superseded. |
| **v8.1** | **2026-10-05** | **Forward search judges an unclaimed slot by its published time (§8.4 step 1, §8.3.2 item 4, §21.14, §21.17).** The "already passed" test for an unclaimed position used the undelayed nominal time, while the time shown to the patient is `nominal + Δ`; in a delayed duty a slot whose published time was still ahead was skipped (planned 02:00, 02:16 now, Δ = 15: slot 2 at 02:25 was passed over for slot 3 at 02:35). The test now uses the delay-adjusted slot time, consistent with §8.4a; no delay means no change. Nothing else in v8 changes. |
| **v8** | **2026-10-05** | **Vacated places — approved.** A cancelled, no-show or postponed-away appointment becomes a **record only**: it keeps its row, status, `sort_key` and `requested_slot_time` but **loses its `queue_number`** (NULL, enforced by the `Visit` model); the number returns to the place and goes to its next occupant. The place still reserves one `D` in the cascade, so nobody moves earlier (§12.6, §13 unchanged). The cascade now ranks **places, not rows** (§12.2a), fixing an over-count that consumed "ghost" time after a place was reused. A no-time booking takes the **first empty place** (§8.3.2, §8.4): an unclaimed position, a vacated canonical position, or — staff only — a vacated gap-insertion place (unnumbered, no cap consumed); a vacated place is skipped only if its **cascaded** Expected Time has elapsed. The v7.5 "fresh number" correction is withdrawn: the occupant of a vacated canonical position takes the position's number. Vacated extra places (§8.3.1) are reused by the staff append path. Cancellation takes the session row lock first. Postponement still always issues a new number (§11a.1, explicit choice) and never hands the patient back their own place. Invariants 5 and 10 amended, invariant 20 added; §20.1 R13 (no DDL; data migration nulling `queue_number` on existing cancelled/no_show rows, irreversible — back up first), §20.3 G5 rewritten, §21.17 added. Capacity, channel rules, typed-time routes, the gap cap, idempotency, session start and delay accrual are unchanged. **One-time deployment consequence:** sessions that already contain several rows on one key see Expected Times become earlier once; deploy outside clinic hours. |
| **v7.5** | **2026-10-03** | **The v7 redline is approved, and the placement, confirmation and window rules are settled (product-owner decisions D0–D8).** (D0) Every "Proposed v7 — pending approval" marker is resolved: §8.3 vacated-slot reuse for route (c), the §12.2a cascading recurrence, §20.1 R10/R11 and §20.3 G5 are approved as already implemented, and this document is again the single source of truth. (D1) A typed clock time is mapped onto the **delay-adjusted** timeline, not the undelayed grid. (D2) A typed time is **kept exactly** — a directed claim is no longer snapped to its position's grid time (§12.2b amended); a new appointment's initial Expected Time is the typed time unless the appointment ahead of it is itself running past it. (D3) The 3-per-gap cap is **unchanged** and counts vacated insertions (§8.5 clarified). (D4) A time before the duty effectively starts is refused: the planned start while unstarted, strictly after `actual_started_at` once started. (D5) Advance appointments must start inside the planned duty — patients are refused, staff confirm; Daily appointments are not limited by the window (§7.7, §15 clarified). (D6) A staff Advance booking past the quota is confirmed, stays Advance, and counts in `A`. (D7/D8) Postponement follows the same placement and confirmation rules. **Nothing that differs from what staff typed is applied silently** (§3 invariant 18, §8.4a): every adjustment is confirmed first, the confirmation is bound to the outcome shown, and all staff-facing wording is in clinic language. §8.4a is rewritten (the 2026-09-20 drift proposal is replaced), §21.16 replaced. No schema change. |
| **v7.4** | **2026-09-25** | **`requested_slot_time` shifts by the template-edit cascade's own `start_time` delta — narrow amendment to §12.2b and §6.3.2.** A directed-slot-claim or gap-inserted visit in a session the v7.3 cascade (below) touches has its stored `requested_slot_time` updated by `new_start_time − old_start_time`, in the same update pass and row lock that already writes the session's snapshot fields, preserving the original booking intent instead of leaving it pinned to the stale literal clock time or silently demoting the visit to forward-search placement. Scoped to exactly this one trigger — a strictly-future, in-scope template-edit cascade — and nowhere else; outside it, §12.2b's "never changes once set" still holds exactly as before. Expected Time is not separately recomputed: it falls out of the unchanged `ExpectedTimeResolver`/`ExpectedTimeCalculator` machinery once the stored input changes. A shift that would land at or beyond the new `end_time` routes the visit through the existing postponement mechanism instead of persisting an out-of-window value. A shifted visit's Expected Time change is subject to the same strictly-future-only earlier-movement check (§12.6's sole cascade exception) as every other appointment recalculated by this cascade — no separate allowance is introduced. Fixes a reported defect: a session whose `start_time` was pushed later by a template edit continued to display its directed/gap-inserted appointments (e.g. queue #1, booked at a literal time) at their stale pre-edit time, contradicting the cascade's own stated purpose. |
| **v7.3** | **2026-09-24** | **Template edits propagate to strictly future generated sessions only (§6.3.2, §12.6).** This explicitly supersedes the former blanket statement that a template edit never reaches an already-generated day, but only inside a narrow boundary: matching sessions by clinic, weekday, and template slot identity whose `session_date` is strictly later than today in the clinic's timezone. Today's session and all past sessions are excluded outright, regardless of whether today's session has started or has bookings. The propagated snapshot fields are `start_time`, `end_time`, `max_patients`, `advance_booking_quota`, and `consultation_duration_minutes`. Existing `visits.is_over_capacity` values remain immutable. Existing future appointments that still fit in the new session window receive recalculated Expected Time automatically; appointments whose original slot no longer exists go through the existing cancel-in-place/new-appointment postponement mechanism. This is also the sole exception to §12.6's never-earlier rule, and only for those strictly future sessions. No stored Expected Time or new placement mechanism is introduced. |
| **v7.2** | **2026-09-21** | **Requested-time delay isolation — approved and implemented (new §12.2b).** A directed slot claim (route b) or a gap insertion (route a)'s own `nominal_slot_time` at creation is now the literal requested clock time itself — snapped to the claimed position's grid for a directed claim, used as typed for a gap insertion — with **no `Δ` term added, ever, regardless of timing**. Fixes a real defect: a staff member typing a literal clock time into an already-delayed session previously saw it inflated by delay that predated their request (e.g. a `15:45` request could publish `20:00`). The cascade recurrence itself (`start(r) = max(nominal_slot_time(r), effective_finish(r-1))`, §12.2a) is untouched — it remains the only way delay reaches such an appointment after its creation, when a genuinely-overrunning predecessor is immediately ahead of it in the queue. `PostponementService::assertNotEarlier()` is deliberately left unchanged: a same-day postponement whose literal time computes earlier than the target's currently-published promise is still rejected outright (`POSTPONE_WOULD_MOVE_EARLIER`), which will now fire more often in a delayed session — expected, not a defect — and the staff-web postponement screen now surfaces the exact promised time from the rejection payload. **New `visits.requested_slot_time` column** (nullable, additive; §20.1 R12). **Decision A (approved, supersedes this entry's own companion document's former "out of scope" conclusion on Open Question 5/§9.1(a)):** while a session is unstarted, every appointment's published Expected Time now incorporates the session's *live*, growing pre-start delay — a deliberate reversal of the previously-tested "pinned at nominal until Start" behavior, delivered via a live flat-`Δ` substitution for ordinary ranks and a virtual rank-0 predecessor (`effective_finish(0) = plannedStart + live pre-start delay`) for directed/gap-inserted ranks, so the latter's own `nominal_slot_time` still never carries `Δ` directly. **Decision B (approved, resolves the companion document's Open Question 6):** two gap insertions in the same gap (up to 3, §8.5) requesting the same or near-identical literal time are no longer permitted to collide — the later one's own `requested_slot_time` is shifted, at creation time, to clear the earlier one by at least `D` (§12.7 rules 1/3), scoped to that one gap only. Full design and worked examples: `docs/REQUESTED_TIME_DELAY_ISOLATION_PLAN.md` (companion document, now marked IMPLEMENTED). |
| **v7.1** | **2026-09-20** | **Session completion now also requires the planned end to have passed (§15, invariant 4, §21.7) — approved and implemented, not a draft.** Reverses one half of a previously deliberate, tested design point: a session whose appointments all finish before the planned end no longer completes immediately — it waits until the planned end arrives. The other half is unchanged: a session with outstanding work still never auto-closes, refuses bookings, or warns for running past its planned end. Completion is now three conditions, not two — the existing "at least one appointment" and "no non-terminal appointment" tests, plus `now >= session.end_time` — evaluated identically regardless of which of two triggers asks: the existing mutation-triggered re-check (inside the same transaction as the appointment write that makes the last one terminal, sufficient whenever the planned end has already passed by then) and a new periodic sweep, `sessions:complete-finished` (every minute, `open` sessions only, not `paused`), needed only for the case where every appointment is already terminal before the planned end arrives and nothing further touches the session to re-trigger the check. No schema change — `session.end_time` already exists and is compared in the clinic's timezone via the existing `SessionSchedule::plannedEndAt()`. `STAFF_API_DOCS.md` §7.5 updated to match. |
| **v7** | **2026-09-20** | **Approved with v7.5 (2026-10-03); originally a draft.** Three behavioral amendments drafted for review, all clinic-stakeholder-requested: **(1) §8.3 "Available slot" widened for route (c) only** to include a position vacated by a `cancelled`, `no_show`, or same-day-postponed-away visit, at the identical `sort_key` — requires re-scoping `v_sv_sk_uq` to the existing `is_live` generated column (widened to also exclude `no_show`) rather than `is_active`; `v_sv_qn_uq` explicitly stays on `is_active` (new §20.3 G5) so a vacated visit never loses exclusive claim to its own `queue_number`. Named side effect: widening `is_live` also frees a `no_show` visit's attendee name for re-booking by the same account (§4.1). **(2) §12.2–§12.4's flat, session-wide delay scalar replaced by a new §12.2a per-rank cascading recurrence** — only the actual chain of affected appointments shifts, by exactly the overrun, and a naturally-slack later appointment absorbs delay and stops the cascade with no special-cased distance logic; a live in-progress overrun is now visible before completion, to the exact minute; pause/resume interruption is deliberately kept as a flat, global term (justified explicitly) rather than folded per-rank, so `accumulated_delay_seconds` is narrowed in meaning (no DDL change) rather than fully retired. **(3) New §8.4a** distinguishes a genuinely-elapsed requested time (still a hard `REQUESTED_TIME_IN_PAST`/`POSTPONE_TIME_IN_PAST` refusal) from schedule drift moving a named position's real slot later than its literal clock value (now a propose-then-explicit-confirm flow, never a silent substitution) — this also closes a confirmed pre-existing implementation defect where `PositionClaimService::claimAtRequestedTime()` already silently substituted a different slot in exactly the drift case. **No change proposed for the zero-Advance-appointments case** (§6.3) — confirmed already correctly implemented. New acceptance suites §21.15, §21.16, and additions to §21.4's monotonicity suite. Full implementation plan and open-questions list: `docs/SCHEDULING_V7_IMPLEMENTATION_PLAN.md`. The product owner signed this off in v7.5; every annotation formerly marked pending is now in force. |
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

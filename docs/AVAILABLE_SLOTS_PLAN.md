# Staff Booking — Choosing From Available Slots: Plan and Impact Analysis

**Status: IMPLEMENTED on 2026-10-06** (Spec v12 applied on the product owner's instruction to execute the plan; see §13 for what was built and verified). This document remains the design record. The decisions of §7 were all taken as written. **Date:** 2026-10-06 (revised the same day, see §0) · **Base:** Scheduling Spec v11 · **Audience:** backend, web and Flutter staff-app developers.

The mobile-facing half of this plan is [`MOBILE_STAFF_AVAILABLE_SLOTS.md`](./MOBILE_STAFF_AVAILABLE_SLOTS.md).

---

## 0. Summary

Today a secretary adding a patient has two choices: leave the time empty and let the server pick (route (c), invisible to her), or type a clock time (v10 typed-time location). She cannot see which places are free.

This plan adds a **read endpoint that lists the times a booking could take** and an **optional `slot_key` on the existing booking request** that names one of them. Typing a time keeps working exactly as it does; omitting both keeps working as it does. Nothing is stored, nothing is reserved, no migration is needed, and the placement engine gets one new entry point that reuses the predicate it already uses for the automatic search.

**Product-owner decisions (2026-10-06):**

| Question | Decision |
|---|---|
| What does the list contain? | **The first empty slot** (the first position nobody has booked), **every vacated place** still ahead (cancelled, no-show, postponed away, or released by "Examine now" out of turn), and **the end of the queue**. Typing an exact time stays available. |
| How is it shown? | **As times only.** The screen does not say why a time is available — no labels, no reasons, no chips. |
| No selection made? | The automatic path **stays allowed** (API unchanged). The screens preselect the earliest listed time, so the common case is one click. |
| Advance / Daily (D2) | **Label-aware on future days; on the current day every remaining place is a Daily place** and all of them are offered (§3.2). |
| Scope | **Booking only.** The endpoint is designed so the postpone screen can reuse it later; the postponement path is not touched now. |

**Revision of 2026-10-06 (second pass).** The first empty slot is now always listed (it used to appear only when it happened to be the automatic pick); the response and the screens drop labels, reasons, numbers and the extra-appointment flag; D2 is answered with the "current day" rule; and because the screen no longer explains an extra appointment, the existing confirmation for it is **kept** (rule 4, D3).

---

## 1. What exists today (verified in the code)

| Concern | Where | Behaviour |
|---|---|---|
| Entry point | `POST /api/v1/staff/sessions/{sessionVisit}/visits` → `SessionController::storeVisit` → `BookingService::create` | Optional `requested_time` (`H:i`). Idempotency key required. |
| No time | `PositionClaimService::claimFirstForwardPosition` | First place at-or-after now the booking's channel may take: an unclaimed map position, a vacated canonical position, or (staff only, numberless booking) a vacated insertion place. Elapsed places are skipped. If none and the caller is staff, `appendBeyondMap` opens an extra appointment. |
| Typed time | `SessionPlacement::locate` → `claimAtRequestedTime` (Spec §8.3, v10) | Located among the **published** appointments; kept to the minute as typed; confirmations `placed_after_overlap`, `moved_to_next_available`, `extra_appointment_on_duty`, `outside_advance_window`. |
| Web | `resources/views/staff/patients/create.blade.php`, `public/js/staff/add-patient.js` | A «تحديد وقت» toggle that reveals a plain `<input type="time">`. Nothing tells her which times are free. |
| Mobile | Same API | Same two choices. |

**Why "just echo a listed time into `requested_time`" is not good enough.** Published times carry seconds whenever the cascade is driven by `now` or by a recorded `ended_at` (a running consultation that overruns, the room-busy floor), but `requested_time` is `H:i` — a listed 10:04:37 would be sent as 10:04:00, which is *before* the place's start and, at the moment of the request, can already be *before `now`* (`REQUESTED_TIME_IN_PAST`). A time can also coincide with two adjacent ranks. A listed place must therefore be identified by what it **is**, not by when it is shown. See §3.4.

---

## 2. Vocabulary

- **Place** — a position or key in the session that a new booking may occupy. Four kinds:
  `unclaimed` (a placement-map position nobody claimed), `vacated` (a canonical position whose occupant was cancelled / no-show / postponed away / released, §8.3.2), `vacated_insertion` (the same, but a gap-insertion key — staff only, unnumbered), `extra` (a position past the map, §8.3.1).
- **Candidate catalogue** — the ordered list of places the forward search would walk, for a given channel, at a given `now`.
- **Effective placement channel** — the channel the booking will be classified with (§7.7), downgraded to "any place" when a staff Advance booking is past the Advance quota (`BookingService` already does this).
- **Offered channel** — the channel the *list* and a *chosen* place are judged by: the placement channel, except that on the **current day** it is Daily (§3.2, D2).
- **Slot key** — the internal ordering key of a place (the same value space as `internal_queue_number` in the queue listing). It identifies the place; it is never an authorization.

---

## 3. Design

### 3.1 One catalogue, three consumers

The single new idea in the engine: **the forward search stops being "find the first" and becomes "enumerate, then take the first"**.

```
PositionClaimService::availablePlaces(placement, now, channel, enforceAdvanceWindow, mayReuseVacatedInsertion)
        └── list<PlacementResult>   // the exact objects the forward search returns today, in queue order

claimFirstForwardPosition  = availablePlaces(placementChannel)[0] (or append beyond the map)   ← route (c), unchanged result
AvailableSlotsService      = selects from availablePlaces(offeredChannel)                      ← new read endpoint
claimChosenPlace(slot_key) = the availablePlaces(offeredChannel) entry whose key matches, else refused   ← new route (c′)
```

The list and the chosen-place claim use the **same** channel and the same predicate (`positionIsTakeable`, `firstTakeableVacatedInsertion`, `vacatedExtraPositions`), so a listed time can always be taken (until someone else takes it) and the list **cannot drift** from the booking. This is the central Clean Code decision of the plan: no second implementation of "is this place available", anywhere — not in the controller, the resource, the web script or the app.

`PlacementResult` already is the candidate (route, position, key, queue number), so **no new DTO enters the engine**.

### 3.2 What the list contains

Computed for the **offered channel**, with `mayReuseVacatedInsertion = true` and `enforceAdvanceWindow = false` (staff). Three groups, merged and de-duplicated:

| Group | Definition |
|---|---|
| **First empty slot** | The first catalogue entry that is an **unclaimed** map position — the first place nobody has ever booked and whose time has not passed. |
| **Vacated places** | Every catalogue entry that is a vacated place (cancelled, no-show, postponed away, released by an out-of-turn examination — canonical, insertion, or past the map). Elapsed places are already skipped by the catalogue, so only places still ahead appear. |
| **End of queue** | The first catalogue entry whose key is **after the highest claimed key** (live or vacated) — or, when there is none, the extra appointment `appendBeyondMap` would open. |

One place can belong to several groups (on an empty day the first empty slot is also the end of the queue); it is listed once. Entries are ordered by internal key, i.e. queue order, never by `queue_number` or time (§12.7). **The earliest entry is the `default_slot_key`** — the place an automatic booking would take (see the label rule for the one edge case).

**The list says nothing about why a time is on it.** It carries a key and a time, nothing else. The server still decides *which* places qualify; that decision is not exposed.

Not listed: unclaimed positions in the middle of the day that are neither the first empty slot nor after the end. They stay reachable by typing their time (v10 locates the typed time on them).

**The label rule (D2).**

- **Future days:** the offered channel is the booking's channel. A staff booking that will be `advance` is offered only the places an Advance booking may take (Advance-labelled positions, plus the vacated places that rule allows) — the same restriction the automatic path has, which keeps Advance spread across the day (§6.3.2, invariant 11). The override for "I want that other time" is the existing typed time (route (b), deliberately label-free).
- **The current day:** every remaining place is a **Daily** place — unused Advance allocation flows to Daily use (§6.1, §8.3 "Available slot") — so the offered channel is Daily and **all** remaining places are eligible, whatever their map label.
- **What does not change:** the booking's own classification is still decided by §7.7 and invariant 3. A staff booking made today *before the Daily window has opened* is still `advance` (and still counts toward the Advance quota and `A`); the list simply no longer hides today's Daily-labelled places from it. In that one case the earliest listed time can differ from what the automatic path would pick (which would take an Advance-labelled place only); the screens always send the chosen `slot_key`, so they never rely on the automatic pick. Whether such a booking should instead be reclassified Daily is a different, larger policy question and is **not** proposed here.
- A staff Advance booking already past the quota is offered every place on any day, as `BookingService` already places it.

### 3.3 The read endpoint

```
GET /api/v1/staff/sessions/{sessionVisit}/available-slots        (Sanctum, auth:staff)
GET /staff/api/sessions/{sessionVisit}/available-slots           (session cookie, auth:staff_web)
```

- Authorization: `create` on `Visit` for the session's clinic — the very ability the booking needs (`StoreSessionVisitRequest`). Both roles, own clinic only. A patient token is rejected by the guard (`401`, as for every other staff endpoint).
- Throttle: `api-read` on the web mount, as every other web read.
- A session that is not `open` (paused, completed or cancelled) answers `409 SESSION_NOT_ACTIVE`, exactly as booking does — there is nothing to offer when nothing can be booked; a past date is not bookable either (`ChannelRefusal::SessionDateInPast`, `422`).
- **No patient data**: no names, ids or phones — only keys and times.

Response (`data`):

```json
{
  "session_id": 812,
  "generated_at": "2026-10-06T09:20:00+03:00",
  "default_slot_key": 5000,
  "slots": [
    { "slot_key": 5000, "time": "2026-10-06T09:40:00+03:00" },
    { "slot_key": 7000, "time": "2026-10-06T10:00:00+03:00" },
    { "slot_key": 9000, "time": "2026-10-06T10:20:00+03:00" }
  ]
}
```

| Field | Meaning |
|---|---|
| `slot_key` | Send back as `slot_key` to take this place. Opaque to clients. |
| `time` | The Expected Time the appointment **would be published at** — a derived estimate that can only move later (§12.6), never a promise. |
| `default_slot_key` | The earliest entry. Always present, always one of `slots`. |

Deliberately **absent**: labels, reasons, queue numbers, an "extra" flag. Nothing on the screen needs them, and a field no client uses is a field to maintain. (The queue number the patient receives is in the booking's `201`; an unnumbered insertion place is reported there as `queue_number: null`, with the existing "assigned when called" wording.)

**The listed `time` must equal the `expected_time` returned by booking that slot** when nothing changes in between. That is the contract the parity tests pin (§8). It requires a *what-if* of the real cascade, not `nominal + Δ`: an unclaimed position can be pushed later by a predecessor (queue pushed by the room-busy floor, an overrunning consultation), and a hole has its own cascaded start. See §3.6.

### 3.4 The write path: `slot_key` (route (c′))

`POST /sessions/{id}/visits` gains one optional field, `slot_key` (integer ≥ 1). Rules:

1. **Mutually exclusive with `requested_time`** (`prohibits`), `422` otherwise. Omit both → automatic, unchanged.
2. Inside `BookingService::create`, after the session lock and after the existing channel / duplicate / capacity checks, the placement step asks `PositionClaimService::claimChosenPlace(...)`. It re-derives the catalogue **under the lock**, for the offered channel, and takes the entry whose key equals `slot_key`. The client's key is never trusted: it is a lookup key into a server-computed set, scoped to the session in the route.
3. Not in the catalogue (taken by someone else, elapsed, not offered to this channel, wrong session, nonsense) → refusal `ChosenPlaceUnavailable` → **`409 SLOT_NO_LONGER_AVAILABLE`**. Nothing is created, keyed or numbered. The chosen place may also be the extra appointment (the end of the queue when nothing else remains); it is recognised the same way, by key.
4. Found → the result is exactly what the automatic search produces for that place: `ForwardSlotClaim` (key, position, number = the position) or `VacatedInsertionReuse` (key, no number, no cap use). Everything after is unchanged: `requested_slot_time` is the promised time (`promisedTimeFor`) or null, `is_over_capacity` snapshot, events, idempotency.
5. Confirmations that remain: `OVER_CAPACITY_CONFIRMATION_REQUIRED`, `ADVANCE_QUOTA_CONFIRMATION_REQUIRED`, and `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `outside_advance_window` — **and with `extra_appointment_on_duty` when the chosen place is the extra appointment**, because the screen no longer explains that the time is after the last position (rule 4, D3). `placed_after_overlap` and `moved_to_next_available` cannot arise: they exist because a typed time can differ from the outcome, and nothing was typed.

**Rejected alternative: echo the time into `requested_time`.** It needs no engine change, but the seconds / minute-precision mismatch (§1) and the "two ranks, one time" ambiguity make it fail in precisely the interesting cases (a delayed queue). Rejected.

**Rejected alternative: reserve ("hold") the listed slot for N minutes.** It would add stored placement state — a new source of truth Spec §20.2 forbids — and turns an idle browser tab into a blocked place. Staleness is handled by the lock-time recheck and a 409.

### 3.5 Race handling, in one paragraph

The list is read without a lock and is advisory. Two things can invalidate it: another booking (staff or patient) takes the place, or the clock passes the place's time. Both resolve at the only moment that matters — the booking transaction, under the session row lock (§17) — as `409 SLOT_NO_LONGER_AVAILABLE`, after which the client refreshes the list and the employee picks again. A listed time can also move *later* between list and booking (never earlier): the response's `expected_time` is the truth, and the screens caption the list «الوقت المتوقع».

### 3.6 Single source of truth for time and channel

Two small extractions, both **pure refactors with no behaviour change** (existing tests stay green):

- **Channels.** `BookingService::determineChannel` (staff branch) and `advanceQuotaExceededByStaff` decide the channel and whether placement is downgraded to "any place". The listing needs the same answers plus the D2 offered channel. Extract them to one collaborator (`StaffPlacementChannelResolver::resolve(session, clinic, now)` → classification channel, placement channel, offered channel, over-quota flag) used by both; the confirmation exception stays in `BookingService`.
- **What-if Expected Time.** `ExpectedTimeResolver::loadSessionState` builds ranks and runs `cascadingTimeline`. Refactor so the timeline can be built from a visit collection plus **one hypothetical occupant** (`projectStartIfBooked(session, key, promisedTime)`), without touching the per-request memo. The listing, and later the confirmation payload, then show the same number the cascade will publish.

### 3.7 What is *not* needed

No migration, no new column, no stored list, no config, no new event, no change to `visits`, `session_visits` or any index. The endpoint is derived data, like Expected Time (§20.2 F5). Vacated reasons are not needed in the payload, so `SessionPlacementBuilder` needs no extra column either.

---

## 4. Rules that change, could change, or are at risk — and the resolution

Legend: **CHANGES** = spec text changes · **AT RISK** = would be violated without the stated resolution · **UNCHANGED** = reviewed, deliberately kept.

| # | Rule (Spec) | Verdict | Impact and resolution |
|---|---|---|---|
| 1 | §8.3 "three routes — do not conflate" | **CHANGES (additive)** | Add **(c′) slot claim, place chosen by the employee**. It is not a new placement mechanism: it is route (c) with the employee choosing among the offered candidates instead of taking the first. Same keys, same numbers, no cap. |
| 2 | §8.4 step 1 "the first empty place at-or-after now" | **CHANGES (extended)** | "…or the place the employee names from the offered list." Eligibility (not elapsed, number not taken, vacated-insertion rules) is the **same predicate**, so no new availability rule exists. |
| 3 | §6.3.2 / invariant 11 — Advance spreads across the day; §6.1 unused Advance flows to Daily | **AT RISK → protected, with the D2 current-day rule** | A label-free list would let Advance cluster at the front on future days: there the list is label-aware and the typed time is the override. On the current day the remaining places are Daily places (§6.1), so every one is offered — which is already what the automatic path does for a Daily booking. Classification (§7.7, invariant 3) is untouched; the one visible effect is that a staff booking made today before the Daily window opens, still `advance`, can sit on a Daily-labelled place. |
| 4 | §8.4a / Inv. 1 — nothing differing from the request is applied silently | **UNCHANGED, partly n/a** | There is no typed time to differ from, so `placed_after_overlap` and `moved_to_next_available` do not apply. `outside_advance_window`, the quota and over-capacity confirmations do — and so does **`extra_appointment_on_duty`**: with a times-only screen nothing tells the employee that a time is an extra appointment past the last position, so the existing confirmation is kept for it. |
| 5 | §8.4 corollary, §8.4a item 3 — `REQUESTED_TIME_IN_PAST` / `…_BEFORE_SESSION_START` | **UNCHANGED, n/a** | They guard typed times. A chosen place is guarded by availability (its time must not have elapsed), reported as `SLOT_NO_LONGER_AVAILABLE`. |
| 6 | §8.4 step 1 / §8.3.2 item 4 — an elapsed place is never offered ("no Expected Time in the past") | **UNCHANGED** | The catalogue skips elapsed places, so a list is **never stale on the early side**; it can only expire. Clients drop a slot whose `time` has passed. |
| 7 | §8.3.2 item 6 — a vacated gap-insertion place is staff-only and unnumbered | **UNCHANGED** | Listed as a time like any other; booking it leaves `queue_number: null`; it consumes no cap and no new key. Postponement's re-booking and patients never get it — and the list is a staff-booking list. |
| 8 | §8.5 — 3 insertions per gap | **UNCHANGED** | A chosen place creates no new key (a position, a vacated place, or an append). No cap is consumed. |
| 9 | §18 capacity, `is_over_capacity` snapshot | **UNCHANGED, with a note** | Availability is not permission (§8.3). A place released by "Examine now" out of turn frees no seat (v11): booking it can still return `OVER_CAPACITY_CONFIRMATION_REQUIRED` even though the list shows it. Already handled by the existing dialog. |
| 10 | §12.2b — `requested_slot_time` is immutable except the template cascade | **UNCHANGED** | A chosen place stores what route (c) stores: the promised time while delay runs (`promisedTimeFor`), otherwise nothing. No typed time is recorded. |
| 11 | §12.6 / §13 never earlier, no pull-forward | **UNCHANGED** | Taking a hole or an unclaimed place moves nobody earlier; it may push later appointments later, as any placement does. |
| 12 | §5, invariant 5 — no renumbering | **UNCHANGED** | A vacated canonical place hands over its own number; nobody else's number or key is written. |
| 13 | §17 idempotency | **CHANGES (extended)** | `slot_key` is part of the hashed payload (the middleware hashes `request->all()`): same key + different slot → `409 CONFLICT`; replay → the original booking. Clients use a new key whenever the patient or the selection changes. |
| 14 | §9 manual staff additions | **CHANGES (text)** | Add one bullet: a staff addition may name an offered place. |
| 15 | §10 / §8.3.2 item 12 released place | **UNCHANGED, now offered** | A place released by an out-of-turn examination is offered like any vacated place. |
| 16 | Invariant 16 (no early Daily for patients) | **UNCHANGED** | Staff-only endpoint. A patient token cannot reach it; no Daily opportunity is exposed to patients. |
| 17 | §8.3 v10 typed-time location | **UNCHANGED** | Typing a time behaves exactly as before. |
| 18 | §20.2 forbidden state | **UNCHANGED** | No stored Expected Time, no persisted map, no hold, no actor. |

**Rules deliberately not touched:** postponement (§11a), patient booking, the automatic path, the queue listing, session start/pause/resume, notifications, the Filament admin.

---

## 5. Impact by area

| Area | Impact |
|---|---|
| **Placement engine** | `PositionClaimService`: `availablePlaces()`, `claimChosenPlace()` (which also tags a chosen extra place with `extra_appointment_on_duty`); `claimFirstForwardPosition` re-expressed on top of the catalogue. `PlacementRefusal::ChosenPlaceUnavailable`. `SessionPlacement` / `SessionPlacementBuilder` need no new data. |
| **Booking service** | `BookingRequest::$chosenSlotKey`; `create()` passes it through. Channel decisions extracted (§3.6). No change to lock order, capacity, snapshot or events. |
| **Expected Time** | `ExpectedTimeResolver` what-if (§3.6). Pure derivation, nothing stored. |
| **HTTP** | One invokable controller + one resource; `StoreSessionVisitRequest` gains `slot_key`; two route registrations (mobile `routes/api/v1/staff.php`, web `routes/web/staff-api.php`). `ApiErrorCode::SLOT_NO_LONGER_AVAILABLE` (409). |
| **Authorization / security** | Policy `create` on `Visit` for the session's clinic; cross-clinic → 403; unauthenticated → 401; patient token rejected. `slot_key` is validated as an integer and used only as a lookup into a server-computed set for the route's session (no IDOR across sessions or clinics). Response carries no PHI and no internal reasoning. No raw SQL, no new HTML output (JSON only; the web script writes with `textContent`). CSRF unchanged (GET + the existing POST). |
| **Database** | **None.** No migration, no index, no column. |
| **Concurrency** | Unchanged: session row lock first; the catalogue is rederived under it. The listing takes no lock. |
| **Idempotency** | See rule 13. |
| **Realtime (SSE)** | No new event. A booking by slot publishes the same `visit.changed` (`booked`) and `session.queue_recalculated` as any booking. Screens showing the list refresh it on those events (when they already hold a stream), on date change, after a submit, and on `SLOT_NO_LONGER_AVAILABLE`. |
| **Notifications** | Unchanged. |
| **Patient API and web** | Unchanged. Patients still never choose a place. A patient can take a place the secretary is looking at: the secretary gets the 409 and a refreshed list. |
| **Postponement** | Unchanged now. The endpoint is session-scoped and read-only, so the postpone screen can reuse it later for a same-day target (with the §11a never-earlier check), at which point a vacated insertion place must be filtered out (it is unnumbered, and a postponed patient always receives a number). |
| **Web dashboard** | `create.blade.php` + `add-patient.js` (+ `api.js`): see §9. |
| **Flutter staff app** | New list UI, optional field; see the mobile document. Not a breaking change: an old build keeps working. |
| **Performance** | One listing = the read work of one booking attempt (placement snapshot: three small queries plus the resolver's one) plus one what-if cascade per listed entry (O(n) over at most ~100 ranks, no I/O). No N+1, no polling endpoint, `api-read` throttle on web. The list is short by definition (first empty slot + end of queue + the vacated places). |
| **Documentation** | `STAFF_API_DOCS.md` (§7.9 request table, new §7.9a, §10 summary, change log), `STAFF_SSE_DOCS.md` (client note), `MOBILE_STAFF_AVAILABLE_SLOTS.md` (new), `SCHEDULING_ALGORITHM_SPECIFICATION.md` (v12), `CLAUDE.md` (§6 bullet, §7 version line). |

---

## 6. Spec v12 redline (to be approved, then applied)

Proposed text, kept to the minimum:

1. **§8.3 table** — new column **(c′) Slot claim, place chosen**. *Who:* clinic employee choosing from the places offered for the session. *Where:* the named place (its key and, for a numbered place, its number). *Cap:* No. *Capacity:* §6.1 / §18 as route (c).
2. **§8.4 step 1** — append: "A staff booking may instead name one of the places this search would consider; the booking takes it if, **under the session lock**, it is still among them, otherwise it is refused (`SLOT_NO_LONGER_AVAILABLE`) and nothing is created. The elapsed-time and number conditions are the search's own. The label condition is the search's own on a future day; on the **current day** every remaining place is a Daily place and is offered whatever its label (§6.1)."
3. **§8.4a** — note that `placed_after_overlap` and `moved_to_next_available` concern a typed time; a chosen place raises only `outside_advance_window` and, for an extra appointment, `extra_appointment_on_duty` (plus the quota and over-capacity confirmations).
4. **§9** — bullet: a staff addition may name an offered place.
5. **§17** — the chosen slot is part of the request the idempotency key covers.
6. **§21.21 (new)** — acceptance scenarios from §8 below. **§22** — change-log row "v12".
7. **`CLAUDE.md` §6** — one bullet "Staff may choose a place from the offered list (v12)": same eligibility as route (c), except that the current day offers every remaining place; the list is derived, never stored, and carries no explanation; the listed time equals the published time; stale → 409; no hold. Version line in §7 moves to v12.

Two code/spec observations found while reading, to settle in the same redline (neither is part of this feature's scope):

- **`SessionPlacement::projectedStartAt` ignores the v11 room-busy floor**, so a typed time placed right after an out-of-turn consultation is projected (and confirmed) earlier than the cascade then publishes. **Confirmed on 2026-10-06 by a probe** (§13) and handed to a separate task: replace it with the §3.6 what-if.
- **Spec §8.3.1 (v8) says a vacated extra position is reused only while its cascaded time has not elapsed; `appendBeyondMap` applies no elapsed check** (the read-time floor at `now` keeps the published time valid). The catalogue follows the **code** so that the list equals the automatic result; v12 should state the rule the code implements.

---

## 7. Decisions

| # | Decision | Status |
|---|---|---|
| D1 | Approve the Spec v12 redline of §6 (route (c′)). | **Pending.** Recommended: it is the smallest change that gives a stable, race-safe selection. |
| D2 | Label-aware list for Advance bookings; on the current day every remaining place is Daily and offered. | **Answered 2026-10-06** and reflected in §3.2, rule 3 and §6 item 2. |
| D3 | Does choosing the **extra appointment** skip the `extra_appointment_on_duty` confirmation? | **Changed by the times-only decision:** the first draft recommended skipping it because the list would say "extra appointment". With no explanation on screen, the plan now **keeps** the confirmation. Pending a nod; skipping it is a one-line change. |
| D4 | Caption. | The list carries one caption above it, «الوقت المتوقع» (an estimate, not a promise); no per-row text. Pending a nod. |

---

## 8. Test plan

Backend (run in the container per `SETUP.md`; see §11):

**Unit — `tests/Unit/Services/Scheduling/`**
- `AvailablePlacesTest`: unclaimed / vacated / vacated-insertion / extra; channel-aware on a future day (Advance sees Advance-labelled only; Daily sees all; over-quota staff Advance sees all); **offered channel is Daily on the current day**; elapsed places skipped (vacated by cascaded time, unclaimed by `nominal + Δ`); numbers already taken skipped; **the first entry equals the forward-search result** wherever the offered and placement channels coincide (parity property).
- `ChosenPlaceClaimTest`: accepts an eligible key; refuses elapsed / taken / not-offered / unknown / another session's key; vacated insertion only when `mayReuseVacatedInsertion`; a chosen extra place carries `extra_appointment_on_duty`.
- `ExpectedTimeWhatIfTest`: what-if equals the real resolver after the booking is created — plain, delayed (start floor), overrunning predecessor, room-busy floor, hole, extra.

**Feature — `tests/Feature/Booking/`**
- `AvailableSlotsEndpointTest`: shape (**exactly** `slot_key` and `time` per entry — no labels, reasons, numbers or names); the three groups appear (first empty slot, every vacated place, end of queue) and merge when they coincide; ordering by key; `default_slot_key` is the earliest entry; each vacated source (cancelled, no-show, postponed away, examined out of turn); future Advance day vs today; not-started and started; with delay; paused/completed/cancelled → 409; **authorization matrix** (both roles allowed; cross-clinic 403; unauthenticated 401; patient token rejected).
- `StaffBookingChosenSlotTest`: for each kind, key / number / `expected_time` equal what was listed; a vacated canonical place hands over its own number; a vacated insertion stays unnumbered and the 3-per-gap cap is untouched; `slot_key` with `requested_time` → 422; stale slot (a patient takes it between list and post) → 409 `SLOT_NO_LONGER_AVAILABLE`, nothing created; elapsed → 409; over-capacity confirmation flow; Advance quota and `outside_advance_window`; **a chosen extra place → 409 `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `extra_appointment_on_duty`, then 201 on confirmation**; idempotent replay returns the same booking; same key with a different `slot_key` → 409 `CONFLICT`; `is_over_capacity` snapshot; **nobody renumbered, nobody earlier**; channel is not forced to Daily (a booking before the window opens stays `advance` even on a Daily-labelled place).
- Regression: existing `StaffBookingTest`, `TypedTimeRoutingTest`, `VacatedPlaceBookingTest`, `VacatedSlotReuseTest`, `ForwardSearchDelayTest`, `PlacementConfirmationTest`, `ExamineNow*`, `Idempotency/*` pass unchanged after Phase 1.

**Web — `tests/Feature/Web/`**: `StaffWebApiGuardTest` extended (the new route answers only to the session guard and not to a bearer token, and vice versa); a script test for `add-patient.js` in the style of `StaffQueueScriptTest`; `StaffWebPagesTest` for the page.

---

## 9. Web dashboard change

`resources/views/staff/patients/create.blade.php`, `public/js/staff/add-patient.js`, `public/js/staff/api.js`:

- After the session loads, call `availableSlots(session.id)` and render a radio list of **times only** (clinic-local, 12-hour Arabic format like the rest of the dashboard). The `default_slot_key` entry is preselected, so the common case stays one click. There is no chip, subtitle, icon or explanation per row.
- «تحديد وقت آخر» reveals the existing `<input type="time">`; choosing a list entry clears it and typing a time clears the selection (mutually exclusive, matching the API).
- The summary line reads «سيُضاف إلى {date} الساعة {time}». After the booking, the existing toast reports the real number (or "وسيحصل على رقمه عند المناداة" when it is `null`).
- On `409 SLOT_NO_LONGER_AVAILABLE`: toast the server message, reload the list, keep the form values. Confirmations (`OVER_CAPACITY…`, `ADVANCE_QUOTA…`, `SCHEDULE_DRIFT…` including `extra_appointment_on_duty`) are unchanged and reuse the existing dialogs.
- Reload the list on date change, after every successful booking, and on window focus. Text is written with `textContent`.

| Item | Arabic copy |
|---|---|
| Panel title | الأوقات المتاحة |
| Caption (once, above the list) | الوقت المتوقع |
| Manual link | تحديد وقت آخر |
| Stale slot | لم يعد هذا الموعد متاحاً. حُدّثت القائمة، اختر وقتاً آخر. |

---

## 10. Work breakdown and order

| Phase | Content | Mergeable alone? |
|---|---|---|
| 0 | Approvals D1, D3, D4; spec v12 text drafted in a branch. | — |
| 1 | **Refactors, no behaviour change:** catalogue extraction, channel extraction, what-if cascade, the two observation tests of §6. Existing suites green. | Yes |
| 2 | Backend feature: refusal + error code, `claimChosenPlace`, `BookingRequest`, request validation, controller + resource + both routes, tests of §8. | After approval |
| 3 | Web screen. | After 2 |
| 4 | Docs: STAFF_API_DOCS, SSE note, mobile document finalised, spec v12, `CLAUDE.md`. | With 2 |
| 5 | Verification (below). Mobile build adopts the document at its own pace. | — |

Files expected: new `AvailableSlotsService`, `StaffPlacementChannelResolver`, `AvailableSlotsController`, `AvailableSlotsResource`, the test files above; modified `PositionClaimService`, `ExpectedTimeResolver`, `BookingService`, `BookingRequest`, `StoreSessionVisitRequest`, `SessionController::storeVisit`, `PlacementRefusal`, `BookingRefusedException`, `ApiErrorCode`, two route files, the three web files, and the docs. (No `VacatedReason` enum is needed: the payload is a key and a time. Two tiny read-model classes, `AvailableSlot` and `AvailableSlots`, carry the service result to the resource.)

---

## 11. Verification and deployment

- **Tests** (host has no PHP): `docker exec medlink_app sh -c "cd /var/www && php artisan test tests/Feature/Booking tests/Unit/Services/Scheduling"`, then the full suite in the background. Nothing in this plan has been run: it is a plan.
- **Manual check** in the browser pane: empty day; day with a cancelled place; a place released by "Examine now"; a delayed session; a future Advance day; today before and after the Daily window opens; the map exhausted (extra appointment); two tabs racing for one place.
- **Deployment:** no migration, no config. Deploy the backend (web screen ships with it); the new mobile build can follow later — the old app is unaffected because every addition is optional.
- **Rollback:** revert the code; no data was written in any new shape.

---

## 12. Risks

| Risk | Mitigation |
|---|---|
| List and booking disagree | One catalogue and one offered channel (§3.1), a parity property test, and a listed time equal to the published time (what-if, §3.6). |
| Employee reads `time` as a promise | One caption «الوقت المتوقع»; the 201 returns the real `expected_time`. |
| Race with a patient or another employee | Lock-time recheck → 409 → refresh (§3.5). No holds. |
| Advance spreading eroded | Label-aware on future days; the typed time is the only override there. On the current day, §6.1 already treats remaining places as Daily. |
| A times-only screen hides that a time is an extra appointment, or a Daily place offered to a not-yet-Daily booking | The extra appointment keeps its confirmation (rule 4); the booking's classification is never changed by the list (rule 3). |
| Hidden dependence on `requested_time` precision | Not used: the place is identified by key. |
| Spec approval delays the feature | Phase 1 is independent and improves the code on its own. |
| Old mobile builds | Additive contract; no breaking change. |

**Optional, out of scope:** a per-entry hint "this delays N later appointments"; reuse in the postpone screen (§5); a stricter "no typed time at all for staff" mode; reclassifying today's pre-window staff bookings as Daily.


---

## 13. Implementation record (2026-10-06)

Implemented as designed, with these specifics.

**Engine.** `PositionClaimService`: `availablePlaces()` (the forward search, listed rather than stopped at the first; `claimFirstForwardPosition` takes its first entry through a generator, so the patient path still stops early), `offeredPlaces()` (adds the extra positions past the map for staff) and `claimChosenPlace()` (looks the key up among the offered places; tags a chosen extra appointment with `extra_appointment_on_duty`). `StaffPlacementChannelResolver` and `StaffPlacementChannels` carry the classification, the placement channel and the **offered channel** (Daily on the current day or past the Advance quota, otherwise the booking's channel). `ExpectedTimeResolver::startsIfBooked()` is the what-if cascade (one query, one cascade per listed place, a transient booked occupant on the key; `->utc()` as production writes it). `SessionSchedule::dayOf()` and the `SessionDay` enum replace two copies of the "date versus today" arithmetic; `CapacityGuard::advanceHeld()` is the Advance count the quota has always used (it counts no-shows), moved out of `BookingService`.

**HTTP.** `GET /api/v1/staff/sessions/{sessionVisit}/available-slots` and the web mount `GET /staff/api/sessions/{sessionVisit}/available-slots` (`AvailableSlotsController`, `ListAvailableSlotsRequest`, `AvailableSlotsResource`); optional `slot_key` on the staff booking request (`prohibits:requested_time`, `prohibited` on the patient request); `409 SLOT_NO_LONGER_AVAILABLE`. `BookingRequest` refuses a chosen key for a patient or together with a typed time. `AvailableSlot` and `AvailableSlots` are the only read-model classes.

**Web.** `create.blade.php`, `add-patient.js`, `api.js`, `ui.js` (`renderOfferedSlots`): times only, earliest preselected, «تحديد وقت آخر» for the typed time, refresh on date change, after a booking, on focus and on `SLOT_NO_LONGER_AVAILABLE`. The old `renderSlotGrid` helper (a grid of shortcuts, unused) was left untouched.

**Docs.** `STAFF_API_DOCS.md` (§7.9, new §7.9a, §10, change log v12), `STAFF_SSE_DOCS.md` (note, v3.3), `SCHEDULING_ALGORITHM_SPECIFICATION.md` (v12: §8.3 route (c′), §8.4, §8.4a, §9, §17, §21.21, change log), `CLAUDE.md` (§6 bullet, §7 version line), `MOBILE_STAFF_AVAILABLE_SLOTS.md`.

**Tests written.** `tests/Unit/Services/Scheduling/AvailablePlacesTest.php` (the catalogue and the chosen-place claim, including the parity property between the first catalogue entry and the automatic search); `tests/Feature/Booking/AvailableSlotsEndpointTest.php` (the reference session, the exact payload keys, no patient data, every vacated source, the label rule on the current day and on a future day, closed sessions, authorization, and **listed time equals the `expected_time` of the created booking** for a vacated place, the first empty slot, the end of the queue, a queue pushed by a patient in the room, and a session running late before its start); `tests/Feature/Booking/StaffBookingChosenSlotTest.php` (each kind, nobody renumbered or moved earlier, exclusive inputs, malformed keys, a place that is gone / taken meanwhile / elapsed / from another session, the vacated insertion place, over-capacity, extra-appointment, Advance-quota and `outside_advance_window` confirmations, idempotency, authorization); `tests/Feature/Web/StaffAddPatientScriptTest.php`; four cases added to `StaffWebApiGuardTest`; the shared fixture is `tests/Feature/Booking/Concerns/BuildsReferenceSession.php`. The what-if is covered by the parity tests rather than a separate unit test.

**Verification actually run (container `medlink_app`).** New tests: all pass (22 unit, 25 endpoint, 29 chosen-slot, 7 script, 4 web-guard). Regression after the refactor, in two passes: `tests/Feature/{Booking,Idempotency,Web,Api,Visits,Sessions}` + `tests/Unit/Services` (894 tests, 17 failures) and `tests/Feature/{Realtime,Notifications,Authorization,Console,Validation,Idempotency,Visits,Booking,Web,Sessions}` + `tests/Unit` (818 tests, 6 failures). Every failure is one already known and unrelated: four `SyrianMobileNumberValidationTest` cases and `SessionMaterializationTest` (phone validation), `PatientQueueScriptTest`, `StaffEndpointsTest::both roles can manage schedule templates` (stale response shape), and the clock-dependent ones — `AutomaticSessionCompletionTest`, `StaffEndpointsTest::starting a session…` and `RequestedTimeDelayIsolationTest::insertions in a pre-start session…` return `401` when the real clock is early in the day and **pass with `ACCESS_TOKEN_TTL_MINUTES=6000 SANCTUM_EXPIRATION=6000`** (run that way: 91 passed, 1 failed — the known stale one). A single full `php artisan test` process runs out of PHP's 128 MB (child process ignores `php -d memory_limit`); use `php -d memory_limit=1024M vendor/bin/phpunit` instead. The top-level admin/Filament feature tests were not re-run: nothing they touch changed. Pint passes on every changed file except one pre-existing `new SyrianMobileNumber()` in `StoreSessionVisitRequest`. **Not done:** a manual run of the screen in the browser (no staff test credentials were available, and the dev database must not be seeded from factories); `node --check` passes on the three changed scripts.

**Observation settled.** The room-busy-floor suspicion of §6 is **confirmed** by a probe: a typed 09:25 right after an out-of-turn consultation that holds the room until 09:30 is created without confirmation and published at 09:30. It predates this feature and is outside its scope; it was handed to a separate task (`SessionPlacement::projectedStartAt()` should be replaced by `ExpectedTimeResolver::startsIfBooked()`). The other observation (§8.3.1 elapsed check for vacated extra places) stands: the catalogue follows the code.

**Deployment.** No migration, no configuration. Deploy the backend (the web screen ships with it); the mobile build adopts `MOBILE_STAFF_AVAILABLE_SLOTS.md` afterwards.

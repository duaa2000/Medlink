# Operational Model Change — Auto-Advance Queue with Staff Override

**Status:** Implemented. **Date:** 2026-09-20. **Amended:** 2026-10-05 — Scheduling Spec v11 (§12).

## 1. Purpose

The clinic's queue used to have a "call" step: staff set an appointment to `called`, and only later — as a second, separate action — set it to `in_progress` to actually begin the consultation. In practice the two actions were almost always taken back to back, the intermediate `called` state added a click without adding a decision, and no other part of the system (numbering, capacity, Expected Time) ever depended on it existing.

This change removes the "call" step and replaces it with a **hybrid** model, decided explicitly after two candidate designs were found to conflict (see §9):

- **The queue advances itself for the ordinary case.** Completing the current patient ("End consultation") automatically admits the next eligible patient by internal ordering key — no separate action needed. Starting or resuming a session does the same for the very first patient.
- **Staff can still override, out of turn, at any time.** "Examine now" makes any eligible patient the current one directly, with an explicit confirmation if doing so would end someone else's consultation first.
- **"Did not attend" is the deliberate exception.** It frees the room but does **not** auto-advance — a no-show is judged to need a staff decision about who's next, unlike an ordinary completion.

This is a UI/workflow simplification, not a scheduling change. It touches none of: booking creation, `booking_channel` classification, the placement map, `sort_key`, the stability of an already-assigned `queue_number`, capacity or `is_over_capacity`, Expected Time derivation, postponement, idempotency, or authorization scoping. All of those are unchanged and continue to behave exactly as `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` and `CLAUDE.md` §6 describe. *(Superseded in part by §12, v11 (2026-10-05): "Examine now" on a patient who goes ahead of others releases that patient's own place, `queue_number` and Expected Time, and adds the room-busy floor to the Expected-Time derivation. Everything else in that list is unchanged.)*

## 2. Before → After

### Status flow

**Before:**

```
booked → called → in_progress → completed
                              → deferred → (called | in_progress | no_show)
              → no_show
              → deferred
```

Two staff actions were needed to start a consultation (`PATCH status=called`, then `PATCH status=in_progress`), both through the same generic endpoint.

**After:**

```
booked   ─┐
deferred ─┼─→ [auto-advance | examine-now] ─→ in_progress ─→ completed ──(auto-advance)──→ next patient
called*  ─┘                                                └─→ no_show  ──(room free only)
```

\* `called` is a **source only**. No code path produces it any more; it survives purely so a row already in that status (from before this change) still works.

### Endpoints

| Action | Before | After |
|---|---|---|
| Start examining the automatically-next patient | `PATCH .../status` `{status: called}`, then `{status: in_progress}` | Nothing — happens automatically when the room frees up (session start/resume, or a completion) |
| Start examining a *specific* patient, out of turn | Not directly supported | `POST .../visits/{visit}/examine-now` |
| End consultation (and auto-advance) | `PATCH .../status` `{status: completed}` | Unchanged endpoint, **new side effect**: auto-admits the next eligible patient |
| Did not attend (frees room, no auto-advance) | `PATCH .../status` `{status: no_show}` (only reachable from `booked`/`called`/`deferred`) | Unchanged, **and now also reachable directly from `in_progress`** — the current-patient card's own "Did not attend" button. Does **not** trigger auto-advance |
| Late / present but not yet seen | `PATCH .../status` `{status: deferred}` | Unchanged |

`called` and `in_progress` are no longer accepted values for `PATCH .../visits/{visit}/status` (`422 VALIDATION_FAILED` if sent) — `in_progress` is reached only via auto-advance or `examine-now`.

### Payload

`GET .../sessions/{sessionVisit}/visits` gained an additive `current_patient` field: the one appointment in `items` that is `in_progress`, or `null`. `items` itself is unchanged — same appointments, same order, same fields. See `STAFF_API_DOCS.md` §7.3 rule 8.

## 3. The "at most one current patient" invariant

Before this change, nothing prevented two appointments from both being `in_progress` in the same session — the generic status endpoint only locked the one row it was changing. Two mechanisms now enforce exactly one current patient, both under the session's row lock:

- **`POST .../examine-now`** (`VisitStatusService::examineNow()`) locks the session, then checks for a sibling `in_progress` visit: *(Amended 2026-10-05, v11: now `ExamineNowService::examine()`, which also checks eligibility and the session state first and may release the target's place — §12. The current-patient check below is unchanged.)*
  - **None found:** the target visit becomes `in_progress` directly.
  - **One found, `confirm_end_current` not sent:** refused with `409 CURRENT_PATIENT_EXISTS`, carrying both patients' identity (`visit_id` and display name) so the client can show who would be affected.
  - **One found, `confirm_end_current: true`:** the existing current patient is completed (identical effect to `PATCH status=completed`, **without** triggering auto-advance below — the target visit is who becomes current, not whoever auto-advance would have picked) and the target starts, atomically, in one transaction.
- **Auto-advance** (`SessionLifecycleService::admitNextEligibleVisit()`, §3a) only ever admits when no visit is already `in_progress` — it is a no-op otherwise.

## 3a. Auto-advance

`SessionLifecycleService::admitNextEligibleVisit()` is called, under the session's existing row lock, from three places:

1. **`start()`** — after recording `actual_started_at`. *(Exception, v11: not when the session is activated by a confirmed "Examine now" — §12.5.)*
2. **`resume()`** — after transitioning `paused → open`. *(Exception, v11: likewise.)*
3. **`VisitStatusService::updateStatus()`**, via the public `admitNextIfRoomFree()` wrapper, **only** when the status being set is `completed` — i.e. only for "End consultation", never for `no_show`, `deferred`, or any other transition.

Each call: if no visit in the session is already `in_progress`, admits the `booked`/`deferred`/(legacy)`called` visit with the **lowest internal ordering key (`sort_key`)** — never by creation order, `queue_number`, or Expected Time — setting `status = in_progress` and `started_at` (if not already set). If a visit is already `in_progress`, or none are eligible, it is a no-op.

**Deliberately not called after `no_show`.** "Did not attend" only frees the room: `current_patient` becomes `null` and nothing is auto-admitted. The Blade dashboard shows a "no patient is currently being examined — press Examine now" prompt in this state rather than hiding the current-patient card outright, so staff always have an explicit next action rather than a queue that looks stalled. This is a deliberate asymmetry: an ordinary completion is judged not to need a staff decision about who's next (the internal order already answers it), while a no-show is judged to.

Auto-advance changes no `queue_number`, no `sort_key`, and nobody else's status — it is the same "become current" transition `examine-now` performs for a patient who is next in line, just automatically triggered instead of staff-chosen. *(Amended 2026-10-05, v11: an `examine-now` that takes a patient out of turn does more — it releases that patient's place and number, §12.3. Auto-advance always admits the lowest-key waiting patient, so it is always the in-turn case, and a released row is never a candidate.)*

## 4. Out-of-turn examination and early patients

`examine-now` carries no eligibility check against Expected Time or queue position — it works on any `booked`/`deferred`/(legacy)`called` visit in the session, in or out of order, overriding whatever auto-advance would otherwise have chosen. *(Superseded in part by §12, v11: it is still free of any Expected-Time or queue-position **gate**, but going out of order now has consequences — the patient releases their place and number and holds the room through the room-busy floor, §12.3 and §12.4 — and the visit's own eligibility and the session's state are checked first, §12.1.)* This is what satisfies every part of the product goal without adding a new backend concept:

- **The current patient is early relative to their Expected Time:** staff can still press "End consultation" whenever the consultation actually ends (auto-advancing to whoever is next), or press "Examine now" on a specific patient regardless of the time — there is no time gate either way.
- **Examine another patient who is already present:** staff press "Examine now" on that patient's row directly; no ordering requirement is enforced, and doing so overrides whichever patient auto-advance would otherwise pick next.
- **Add and examine a patient who is present:** staff use the existing "add a walk-in" flow (`POST .../sessions/{sessionVisit}/visits`, unchanged), then "Examine now" on the resulting row.

No "checked-in" / "present" flag was added. `checked_in_at` remains what it already was: a schema column that exists but is not written by any patient-flow code. Staff judge presence visually, as they already did. Introducing a presence flag would have been a new domain concept outside this change's scope (CLAUDE.md §1/§6), and was explicitly declined when this design was clarified.

## 5. Backward compatibility

- **`called` stays in the `visits.status` enum and in `App\Enums\VisitStatus`.** No migration was made or is planned. A row already in `called` (from before this change, or created directly by the Filament admin panel, which is unaffected) is eligible for auto-advance exactly like `booked`/`deferred`, and still transitions normally via `examine-now` or to `no_show`/`deferred` via the generic status endpoint.
- **No schema change for the status model.** `called_at` remains a column; it simply stops being written going forward, the same way `checked_in_at` already was never written.
- **No renumbering, ever.** Neither auto-advance, `examine-now`, nor the resulting completion of a replaced current patient touches `queue_number` or `sort_key` for any visit. *(Superseded by §12, v11: an `examine-now` that takes a patient out of turn clears **that patient's own** `queue_number` — their `sort_key` stays as the memory of the place. No other patient's number or key is ever touched, and nobody is renumbered. Auto-advance, the in-turn `examine-now` and the completion of a replaced current patient are unchanged.)*

## 6. Incidental fix

`VisitStatusService::TRANSITIONS['in_progress']` did not previously include `no_show`, so the dashboard's existing "Did not attend" button — which has always targeted the current (`in_progress`) patient — would have failed with `409 INVALID_STATUS_TRANSITION` if used. This is now `in_progress → no_show`, matching what the UI already tries to do and what this change's own "exactly two primary actions" requirement needs.

## 7. Known gaps — not resolved by this change

**Gap-inserted `queue_number` assignment.** `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §5 states that a gap-inserted patient (no numbered position claimed at booking) "receives their number when they are called." Investigation for this change found that **no code path, before or after it, has ever actually implemented this** — `VisitStatusService` never wrote `queue_number` under any status transition, including the old `called`. This predates the current change and is not something it introduces or worsens; it is reported here because removing the "call" step removes the specification's only named trigger point for this assignment, without replacing it with a new one. A gap-inserted visit's `queue_number` remains `null` for the life of the appointment today, in both the before and after states — including when it is admitted (automatically or via `examine-now`).

Resolving this requires a specification decision — the smallest options identified during this change's design were "assign it when the visit becomes current" (reinterpreting "called" as "examined," a judgment call on wording the approved spec does not literally make) or "leave `queue_number` permanently unassigned for this case, and update the specification's wording instead of the code." Per this task's explicit instruction, neither was implemented, and the code's current behavior (leave unassigned) is unchanged. This should be raised with whoever owns `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` for an explicit decision before it is acted on.

**`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` itself was not edited.** Its "when called" wording (§5, and the §8.5 worked example) is now stale relative to the operational model, but CLAUDE.md §7 forbids silently rewriting the approved specification. `STAFF_API_DOCS.md` §7.3 rule 5 and `ARCHITECTURE.md` §"Data Flow Example" carry a note pointing back to this document instead. Also unresolved (§9): which specification version — v6.5 or the v6.10 referenced by `feature/staff-web-revisions` — is actually the approved one.

## 8. Arrival reminder (P3a)

A short-lead "be at the clinic soon" patient reminder was in scope for this change. Investigation found it **already implemented, tested, and committed** on another branch (`feature/staff-web-revisions`, commit `fc2c117`) as part of that branch's own (differently-designed, see §9) removal of the call step — discovered via a `notifications.purpose` value already present in the shared dev database with no matching code on `main`. Rather than duplicate it under a second name, this change **adopts that implementation as-is**: `NotificationType::AppointmentReminder30m`, purpose `reminder_30m`, migration `2026_09_18_000001_add_reminder_30m_notification_purpose` (already applied to the shared dev database by that branch's own testing — this change adds the file so it is tracked by version control and reproducible on a fresh install), and the corresponding tier in `SendAppointmentReminders`.

Behavior: fires once, ~30 minutes before a `booked` visit's current Expected Time. Deliberately gated to `status === 'booked'` only — a `deferred` or `in_progress` patient is already at the clinic, so telling them their turn is near would be nonsense. A message only: never changes status, assigns a `queue_number`, or advances the queue. See `docs/NOTIFICATION_SYSTEM_PLAN.md` §2.1 P3a.

## 9. Conflicting prior work found on another branch — resolved

While implementing the arrival reminder, investigation of the shared dev database turned up the `reminder_30m` purpose value with no corresponding code on `main` or this branch. Tracing it led to two commits on `feature/staff-web-revisions` (not on `main`, dated 2026-09-18, two days before this change):

- `fc2c117` — the arrival reminder above, adopted as-is (§8).
- `6fb6f65` — "feat(scheduling): queue advances itself; fix Expected Time accuracy bugs": a design for removing the call step where the queue advances **automatically only**, with no staff override mechanism equivalent to "Examine now". That branch's docs commit also references a scheduling specification at **v6.10**, newer than the v6.5 this change was built against.

**Resolution, decided explicitly (not inferred):** the model implemented here is a **hybrid** of the two designs, not an adoption of either wholesale — auto-advance for the ordinary case (matching `6fb6f65`'s intent), plus an explicit staff override with confirmation (`examine-now`, this change's original contribution), plus a deliberate exception for `no_show` (auto-advance does **not** fire after "Did not attend" — a staff decision is required there specifically). No code was merged or cherry-picked from `6fb6f65` itself; the auto-advance mechanism here (`SessionLifecycleService::admitNextEligibleVisit()`) is an independent implementation of the equivalent behavior, built to fit alongside `examine-now` rather than replace it.

**Still open:** which of `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md`'s versions (v6.5 or v6.10) is actually approved. This was explicitly left unresolved by the person who made the design decision above ("unsure — need to check with whoever owns the spec") and needs a separate follow-up. Nothing in this change depends on scheduling-math sections that differ between those versions, but `6fb6f65`'s own Expected Time bug fixes (assumed-end flooring, keyless-key tie-breaking — see that commit's message) are **not** included here and should be evaluated independently of the queue-advance design question.

## 10. Files changed

**Backend (domain / API — queue advance):**
- [`backend/app/Services/Visits/VisitStatusService.php`](../backend/app/Services/Visits/VisitStatusService.php) — transition table updated; new `examineNow()` method; `updateStatus()` now locks the session before the visit and triggers auto-advance on `completed`.
- [`backend/app/Services/Sessions/SessionLifecycleService.php`](../backend/app/Services/Sessions/SessionLifecycleService.php) — new `admitNextIfRoomFree()` / `admitNextEligibleVisit()`; called from `start()`, `resume()`.
- [`backend/app/Exceptions/Visits/CurrentPatientExistsException.php`](../backend/app/Exceptions/Visits/CurrentPatientExistsException.php) — new.
- [`backend/app/Enums/ApiErrorCode.php`](../backend/app/Enums/ApiErrorCode.php) — new `CURRENT_PATIENT_EXISTS` code.
- [`backend/app/Http/Requests/Api/V1/Staff/UpdateVisitStatusRequest.php`](../backend/app/Http/Requests/Api/V1/Staff/UpdateVisitStatusRequest.php) — `called`/`in_progress` removed from the allowed set.
- [`backend/app/Http/Requests/Api/V1/Staff/ExamineNowRequest.php`](../backend/app/Http/Requests/Api/V1/Staff/ExamineNowRequest.php) — new.
- [`backend/app/Http/Controllers/Api/V1/Staff/VisitController.php`](../backend/app/Http/Controllers/Api/V1/Staff/VisitController.php) — new `examineNow()` action.
- [`backend/app/Http/Controllers/Api/V1/Staff/SessionController.php`](../backend/app/Http/Controllers/Api/V1/Staff/SessionController.php) — additive `current_patient` field on the queue payload.
- [`backend/app/Policies/VisitPolicy.php`](../backend/app/Policies/VisitPolicy.php) — new `examineNow` ability.
- [`backend/routes/api/v1/staff.php`](../backend/routes/api/v1/staff.php), [`backend/routes/web/staff-api.php`](../backend/routes/web/staff-api.php) — new `POST .../visits/{visit}/examine-now` route.

**Backend (arrival reminder, §8 — adopted from `fc2c117`):**
- [`backend/app/Enums/NotificationType.php`](../backend/app/Enums/NotificationType.php), [`backend/app/Enums/NotificationPurpose.php`](../backend/app/Enums/NotificationPurpose.php), [`backend/config/notifications.php`](../backend/config/notifications.php), [`backend/app/Console/Commands/Notifications/SendAppointmentReminders.php`](../backend/app/Console/Commands/Notifications/SendAppointmentReminders.php), [`backend/database/migrations/2026_09_18_000001_add_reminder_30m_notification_purpose.php`](../backend/database/migrations/2026_09_18_000001_add_reminder_30m_notification_purpose.php).

**Web (Blade/JS):**
- [`backend/resources/views/staff/dashboard.blade.php`](../backend/resources/views/staff/dashboard.blade.php) — relabeled button/shortcut text; new "room free" prompt card.
- [`backend/public/js/staff/dashboard.js`](../backend/public/js/staff/dashboard.js) — row action and header/shortcut action now call `examine-now`; new collision-confirmation dialog; renders the "room free" prompt when there is no current patient but work remains.
- [`backend/public/js/staff/api.js`](../backend/public/js/staff/api.js) — new `examineNow()` client method.

**Tests:**
- [`backend/tests/Feature/Api/V1/Staff/StaffEndpointsTest.php`](../backend/tests/Feature/Api/V1/Staff/StaffEndpointsTest.php) — updated existing status-transition tests; new `examine-now` and auto-advance test groups; split the old pause/resume byte-identical test.
- [`backend/tests/Feature/Authorization/PolicyRegistrationTest.php`](../backend/tests/Feature/Authorization/PolicyRegistrationTest.php) — added `examineNow` denial assertion.
- [`backend/tests/Feature/Notifications/ScheduledNotificationJobsTest.php`](../backend/tests/Feature/Notifications/ScheduledNotificationJobsTest.php) — adopted from `fc2c117` (P3a coverage).

**Docs:**
- [`docs/STAFF_API_DOCS.md`](STAFF_API_DOCS.md) — §8.1 rewritten, new §8.1a, §7.3/§7.4/§7.8 rules updated, payload example updated.
- [`docs/ARCHITECTURE.md`](ARCHITECTURE.md) — data-flow step 5 annotated.
- [`docs/NOTIFICATION_SYSTEM_PLAN.md`](NOTIFICATION_SYSTEM_PLAN.md) — unchanged by this branch; `fc2c117` already documents P3a there on `feature/staff-web-revisions` — **follow-up:** that branch's doc changes should be reconciled onto `main` alongside the code once the two branches are merged, since `main`'s copy of this file does not yet mention P3a.
- This document — new. *(v11 additions: §12.8.)*

## 11. Open questions for follow-up

- Which scheduling-spec version (v6.5 or v6.10) is actually approved (§9).
- The gap-inserted `queue_number` assignment gap (§7) needs an explicit specification decision.
- `6fb6f65`'s two Expected Time bug fixes (assumed-end flooring at room-free time; keyless-key tie-breaking) are independent, real fixes not included in this change — worth evaluating and porting on their own merits regardless of how the queue-advance design question resolves.
- Whether `checked_in_at` should ever become a real, written signal is unrelated to this change and was explicitly declined for it — noted here only so it is not re-discovered as "missing" later.
- `docs/NOTIFICATION_SYSTEM_PLAN.md` on `main` does not yet document P3a (see §10) — needs reconciling with `feature/staff-web-revisions`'s copy.

## 12. v11 amendment (2026-10-05)

**Status:** Implemented. **Authority:** Scheduling Spec **v11** (`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §10, §8.3.2 item 12, §12.2a, §7.6, §21.20). Where a sentence in §1, §3, §3a, §4 or §5 above stopped being true it carries a `Superseded … §12` marker that points here; nothing was deleted. Everything not mentioned in this section is unchanged. The section sits after §11 so that the numbering stays in order.

### 12.1 What changed, in one paragraph

`POST /api/v1/staff/visits/{visit}/examine-now` (web mount: `POST /staff/api/visits/{visit}/examine-now`) is now implemented by `App\Services\Visits\ExamineNowService`, moved out of `VisitStatusService`. In one transaction, under the session row lock (session first, then visit), it: (1) refuses a visit that is not waiting (`booked`, `deferred` or legacy `called`) with `409 INVALID_STATUS_TRANSITION`; (2) checks the **session state** and asks for confirmation when the session is not running; (3) asks for confirmation when another patient is already `in_progress` (`409 CURRENT_PATIENT_EXISTS`, unchanged); (4) performs, in order: activate the session (start or resume) **without admitting anyone**, end the current patient (`completed`, `ended_at = now`), then make the target `in_progress` (`started_at = now`), **releasing the target's place and number if it goes ahead of anyone still waiting**. Nothing else is renumbered or re-keyed; nobody is pulled forward.

The check order is the contract: the **visit's eligibility** first (a finished appointment is always refused as exactly that), then the **session state**, then the **current patient**. A request that asks for a confirmation, or is refused, writes nothing and publishes nothing.

### 12.2 `ExamineNowService`

`VisitStatusService` keeps `updateStatus()`, cancellation and the transition table; `examineNow()` no longer lives there. `ExamineNowService::examine()` takes the session row lock first and the visit second — the order every writer in this domain uses, so two operations on one session cannot deadlock — and is the only place that can release a place: `visits.place_released_at` is assigned directly, never mass-filled, so no request body can set it. The request accepts the existing `confirm_end_current` and the new optional boolean `confirm_session_activation` (a non-boolean value is `422`). Authorization is `VisitPolicy::examineNow`; when `confirm_session_activation` is true the caller must also pass `SessionVisitPolicy::start` and `::resume` (all are the same clinic-scope check today, and both staff roles are identical). Another clinic's staff get `403` and nothing is started.

### 12.3 Out of turn — the place is released

*(Spec §10, §5, §8.3.2 item 12, §11; invariants 5, 10, 20.)*

- **Out of turn** means at least one other appointment with status `booked`, `deferred` or `called` has a **smaller internal key (`sort_key`)** than the target. It is judged on the internal key only — never `queue_number`, never Expected Time (Spec §12.7). If nobody waiting sits ahead — the target is simply next, a late (`deferred`) patient who is first in line included — the patient keeps number and place exactly as before ("status-only").
- **Release.** The nullable column `visits.place_released_at` is set, and the `Visit` model clears `queue_number` (NULL) whenever it is set — the same mechanism that applies to a cancelled or no-show visit. `sort_key` stays on the row as the **memory of the place**; `requested_slot_time` is untouched. The patient stays the **same appointment row** — same `id`, same history, same realtime stream — and moves `in_progress` → `completed` like anyone else. A gap-insertion patient (who has no number) releases only the place.
- **The released place is a vacated place** (Spec §8.3.2): still one rank that reserves one consultation duration `D` in the cascade, still counted toward the 3-per-gap insertion cap (the key was issued), and the next booking can take it. A numbered canonical place hands its **own number** (`queue_number = position`) to its next occupant; a released gap-insertion place is reusable by staff only and stays unnumbered. The place is available to route (c)'s forward search only while its **cascaded** Expected Time has not elapsed (the v8 rule, unchanged).
- **The database lets the new occupant share the key.** The unique index `v_sv_sk_uq` is now `(session_visit_id, sort_key, holds_place)`, where `holds_place` is a new STORED generated column equal to 1 when `deleted_at IS NULL AND status NOT IN ('cancelled', 'no_show') AND place_released_at IS NULL`, else NULL. `is_live` is unchanged and still guards one booking per attendee (`v_sv_cp_an_uq`): the patient in the room still blocks a duplicate of themselves. The model helper is `Visit::holdsItsPlace()`.
- **Capacity is unchanged** (Spec §18). The patient in the room **keeps counting**: `booked_count` counts every non-cancelled row, so releasing the place does **not** free a seat, unlike a cancellation. A new booking into the freed place is +1; on a full session a patient is refused and staff are warned (`OVER_CAPACITY_CONFIRMATION_REQUIRED`), exactly as for any booking. `is_over_capacity` is untouched (same row).
- **The released patient cannot go back to waiting.** `PATCH .../visits/{visit}/status` with `deferred` on a visit whose place was released answers `409 INVALID_STATUS_TRANSITION` with `errors.details.reason = "place_released"` (the details also carry `current_status` and `requested_status`). It is **not** refused for a number-less patient who kept their place (an unnumbered insertion examined in turn). `no_show` ("did not attend") and `completed` still work, and postponing the in-room patient still works: the appointment is cancelled in place and a new, later appointment is created with a **new** number, as for any postponed patient.
- **Auto-advance** after a completion picks the lowest-key **waiting** visit; a released row is never a candidate. `queue_number` stays NULL for the released patient for life, also once `completed`.

### 12.4 Expected Time — the room-busy floor

*(Spec §12.2a, §12.5, §12.6, §14.1.)* A patient examined out of turn occupies **the room but no rank**. The new derived term `roomBusyUntil` (never stored, Spec §20.2 F5) is, over every out-of-queue consultation:

```
in progress :  max( started_at + D,  now )
finished    :  max( started_at + D,  ended_at )
```

A quick consultation still holds the room for a full `D`, so nobody is shown an earlier time than while it was running (Spec §12.6); `D` is the session's `consultation_duration_minutes` snapshot. The cascade (`ExpectedTimeCalculator::cascadingTimeline(..., $roomBusyUntil)`) becomes

```
start(r) = max( nominal(r), effective_finish(r − 1), roomBusyUntil )
```

**but the third term applies only to a rank that has a live occupant who has not finished** (waiting or in the room; `RankState::hasOpenOccupant`) — not to a hole (a vacated or released place has nobody waiting and only passes lateness on from the rank before it) and not to a completed rank (its recorded end restarts the chain). Consequences:

- Only appointments whose slot **overlaps** the consultation window are pushed — even if their own time has not "arrived" yet (09:30 while the doctor is busy 09:20–09:35).
- The push **chains** through consecutive ranks, holes included (each hole keeps its `D`); an **unclaimed position (a gap) absorbs it and stops the cascade**; later appointments move only if the delay reaches them.
- The released patient publishes **no** Expected Time (`expected_time: null`).
- **Never earlier:** the floor is non-decreasing (in progress: non-decreasing in `now`; finished: constant), and a `max()` of non-decreasing terms is non-decreasing.
- **Known conservative limit:** in a fully packed queue the lateness also runs through the released place (it keeps holding `D` until someone takes it), because published times are not stored — the price of the never-earlier rule.

Spec §12.5 "No double-counting" (an out-of-turn consultation is absorbed only through the next completion) and the §14.1 sentence "not through an immediate second recalculation" are **superseded for an examined patient who is a recorded appointment**: it is reflected immediately, through this floor. An emergency treated outside the queue and **not** recorded as an appointment (§14.1) is unchanged.

**Reference case (the worked example everywhere).** `D = 15`, planned start 09:00, started on time, clock 09:20. Queue: p1 `completed` (ended 09:12), p2 `no_show` (a vacated place), p3 `booked` #3 (09:30), p4 `booked` #4 (09:45), p5 `booked` #5 (10:00), p6 never booked (unclaimed), p7 `booked` #7 (10:30), p8 `booked` #8 (10:45). Staff press "Examine now" on p5 (p3 and p4 wait ahead, so it is out of turn):

| appointment | before | after |
|---|---|---|
| p3 | 09:30 | **09:35** |
| p4 | 09:45 | **09:50** |
| p5 (the patient in the room) | 10:00 | none (`expected_time: null`, `queue_number: null`, `internal_queue_number: null`) |
| p5's released place, for whoever books it | — | **10:05** |
| p7 (after the empty p6) | 10:30 | 10:30 (the gap absorbs it) |
| p8 | 10:45 | 10:45 |

If p6 were booked: p6 → 10:20, p7 → 10:35, p8 → 10:50. A new no-time booking at 09:20 takes the freed place — **`queue_number` 5, internal key 5000, shown 10:05** (p2's vacated place is skipped because its cascaded time, 09:15, has elapsed).

### 12.5 Session state — confirmation instead of a hint

*(Spec §7.6, §14.2.)* `SessionLifecycleService::activationNeeded()` and `activate()` (with `markStarted`, `markResumed` and `closeOpenInterruption`); the enum `App\Enums\SessionActivation` is `start` or `resume`.

| Session state when `examine-now` is called | Result |
|---|---|
| `open`, started | proceeds |
| `open`, **not started**, planned start passed | `409 SESSION_ACTIVATION_REQUIRED`, `details.required_action = "start"` |
| `open`, not started, **before the planned start** | `422 VALIDATION_FAILED` (the same error as Start; `details.planned_start_at`) — never offered for confirmation, and not relaxed by the flag (Spec §7.6 is absolute) |
| `paused` (started) | `409 SESSION_ACTIVATION_REQUIRED`, `required_action = "resume"` |
| `paused` and **never started** | `409 SESSION_NOT_ACTIVE` (`details.current_status = "paused"`, `attempted_action = "examine"`) — resume through the normal controls first |
| `completed` or `cancelled` | `409 SESSION_NOT_ACTIVE` (`current_status`, `attempted_action = "examine"`) |

The `SESSION_ACTIVATION_REQUIRED` payload is a **confirmation, not a refusal**: HTTP 409 with `errors.details = { required_action: "start" or "resume", planned_start_at: ISO-8601, target_patient: {visit_id, name}, current_patient: {visit_id, name} or null }`. `current_patient` is present when a paused session still has a patient in the room, so **one** dialog can say "resume the session, end X's consultation, start Y's". The server's message is in clinic language: «لم تبدأ الجلسة بعد. تأكيد هذا الإجراء سيبدأ الجلسة ثم يبدأ معاينة المريض.» for `start`, «الاستقبال متوقف مؤقتاً. تأكيد هذا الإجراء سيستأنف الجلسة ثم يبدأ معاينة المريض.» for `resume`.

**This is the explicit exception to §3a points 1 and 2.** With `confirm_session_activation: true`, the same request, in one transaction, starts the session (records `actual_started_at`, freezes the pre-start delay at the last five-minute step — planned 09:00, now 09:20 gives `accumulated_delay_seconds = 1200`) or resumes it (back to `open`, resolves the open pause adjustment and adds the interruption **exactly once** — paused 09:10, now 09:20 gives +600 s), **without auto-admitting the first waiting patient**, and then examines the target. The plain Start and plain Resume endpoints still auto-admit — unchanged. Start stays an explicit human action (Spec invariant 15), records no actor, and is idempotent as a transition: a session that is already running ignores the flag, and `actual_started_at` is never rewritten.

If only `confirm_session_activation` is sent while a patient is in the room, the server answers `CURRENT_PATIENT_EXISTS` and **rolls everything back** (the session is left paused or unstarted); the client then sends both flags.

**Realtime after commit** (the staff stream, and the patient stream for the affected patients): `session.lifecycle_changed` (`started` or `resumed`, only when activation happened); `visit.changed` `status_changed` for the examined visit (with `queue_number: null` and `expected_time: null` when released) and for the ended current patient; and one `session.queue_recalculated` listing every appointment whose Expected Time moved, the examined visit excluded. A refused request publishes nothing.

### 12.6 Contract details clients must follow

All rules are server-side, so the Blade dashboard and the Flutter app must behave identically.

- **`examine-now` success (`200`):** `data.visit` (`StaffVisitResource`) and `data.session {id, status}`. For a released patient: `status: "in_progress"`, `queue_number: null`, `internal_queue_number: null`, `expected_time: null`, `started_at` set.
- **`GET .../sessions/{id}/visits`:** `current_patient` is unchanged. **Ordering:** released rows are listed **after everyone who has a position** (like a row with no key) and report `internal_queue_number: null` — the row still carries its old key internally, which the next booking may share, so reporting it would show two appointments at one position. Everyone else is in `internal_queue_number` order as before. `queue_number` is null for: an unnumbered insertion, a vacated (cancelled, no-show or postponed-away) row, and a **released** patient (in the room or completed).
- **Do not pre-gate the button on `is_started`.** Call the endpoint and answer the 409s; build the dialogs from `details` (names, `required_action`), never from local state. A server that asks again for something already confirmed must not trap the UI in a dialog loop.
- **Number-less rendering by status.** A waiting appointment (`booked`, `deferred`, `called`) with a null number shows «يُمنح رقمه عند المناداة» ("assigned when called"); an `in_progress` or `completed` appointment with a null `queue_number` **and** a null `internal_queue_number` was examined out of turn (a dash, optionally a note — the staff table uses «عُوين قبل دوره فتخلّى عن رقمه»); a vacated row is just a dash. The patient app must never show "Queue number will be assigned when you are called" for an `in_progress` or `completed` visit.
- **Patient API: no new fields.** The exception to "active appointments never lose or change their number": an appointment examined out of turn becomes `status: "in_progress"` with `queue_number: null` and `expected_time: null` (same `id`). The patient screen shows the existing `in_progress` copy ("you are now with the doctor") and no number. Patients ahead of nobody are unaffected; patients pushed later receive only the existing `session.queue_recalculated` entry for their own visit — no new push notification.
- **Golden scenarios S1–S10** (in turn; out of turn; packed; reuse; capacity; not started; too early; paused with a patient in the room; no way back; closed day) are written down with their expected values in Spec §21.20 and verified by the automated tests listed in §12.8.

### 12.7 Intake controls on the home page

> **Update 2026-10-06 — removed from the web.** The staff home page no longer shows these controls (product decision). The paragraph below is kept as the record of what v11 shipped. The two endpoints, the `paused` status, the interruption accounting (Spec §14.2) and the Flutter app are untouched; on the web a paused session is still shown by the session chip and resumed through "Examine now" with `confirm_session_activation`.

The staff web home page gained the **intake controls**, at the top-left above the current-patient card. They use the endpoints the mobile app already has — **no scheduling rule changes**: `POST /sessions/{id}/pause` (`open` → `paused`; the page asks for confirmation first, because pausing blocks all new bookings — patient and staff — and the interruption is added to the delay at resume) and `POST /sessions/{id}/resume` (`paused` → `open`; auto-admits the next waiting patient if the room is free; no confirmation). The controls are shown only while the session is running (`is_started` and status `open` or `paused`), and the label comes from the server's `status`. A repeat is refused `409 SESSION_NOT_ACTIVE` — re-fetch, do not retry.

### 12.8 The appointments-table button was removed — and files changed

The "Examine now" action was **removed from the web appointments table**. It called the generic `PATCH .../status` endpoint with `in_progress`, which has returned `422 VALIDATION_FAILED` since this document's own change of 2026-09-20 (§2: `in_progress` is no longer an accepted value there), so the button could never have worked. It lives on the home page only. The mobile app has no such table, but must use `examine-now`, never `PATCH status in_progress`.

**Backend (domain / API):**
- [`backend/app/Services/Visits/ExamineNowService.php`](../backend/app/Services/Visits/ExamineNowService.php) — new; replaces `VisitStatusService::examineNow()`.
- [`backend/app/Services/Visits/VisitStatusService.php`](../backend/app/Services/Visits/VisitStatusService.php) — `examineNow()` removed; `deferred` refused for a released place.
- [`backend/app/Services/Sessions/SessionLifecycleService.php`](../backend/app/Services/Sessions/SessionLifecycleService.php) — `activationNeeded()`, `activate()`, `markStarted()`, `markResumed()`, `closeOpenInterruption()`.
- [`backend/app/Enums/SessionActivation.php`](../backend/app/Enums/SessionActivation.php), [`backend/app/Exceptions/Visits/SessionActivationRequiredException.php`](../backend/app/Exceptions/Visits/SessionActivationRequiredException.php), [`backend/app/Exceptions/Booking/InvalidStatusTransitionException.php`](../backend/app/Exceptions/Booking/InvalidStatusTransitionException.php) (`placeReleased()`), [`backend/app/Enums/ApiErrorCode.php`](../backend/app/Enums/ApiErrorCode.php) (`SESSION_ACTIVATION_REQUIRED`).
- [`backend/app/Models/Visit.php`](../backend/app/Models/Visit.php) — the release hook and `holdsItsPlace()`; [`backend/database/migrations/2026_10_05_000002_add_place_released_at_to_visits_table.php`](../backend/database/migrations/2026_10_05_000002_add_place_released_at_to_visits_table.php) — `place_released_at`, the generated `holds_place`, and `v_sv_sk_uq` re-scoped (`down()` cannot run once a released place has a new occupant: two rows would share one key); [`backend/database/factories/VisitFactory.php`](../backend/database/factories/VisitFactory.php).
- [`backend/app/Services/Scheduling/ExpectedTimeCalculator.php`](../backend/app/Services/Scheduling/ExpectedTimeCalculator.php) (`roomBusyUntil()`, `cascadingTimeline()`), [`ExpectedTimeResolver.php`](../backend/app/Services/Scheduling/ExpectedTimeResolver.php), [`RankState.php`](../backend/app/Services/Scheduling/RankState.php) (`hasOpenOccupant`), [`OutOfQueueConsultation.php`](../backend/app/Services/Scheduling/OutOfQueueConsultation.php) (new), [`SessionPlacementBuilder.php`](../backend/app/Services/Scheduling/SessionPlacementBuilder.php) (a released row does not hold its place).
- [`backend/app/Http/Controllers/Api/V1/Staff/VisitController.php`](../backend/app/Http/Controllers/Api/V1/Staff/VisitController.php), [`backend/app/Http/Requests/Api/V1/Staff/ExamineNowRequest.php`](../backend/app/Http/Requests/Api/V1/Staff/ExamineNowRequest.php) (`confirm_session_activation`), [`backend/app/Http/Controllers/Api/V1/Staff/SessionController.php`](../backend/app/Http/Controllers/Api/V1/Staff/SessionController.php) (released rows listed after everyone with a position), [`backend/app/Http/Resources/Api/V1/StaffVisitResource.php`](../backend/app/Http/Resources/Api/V1/StaffVisitResource.php) (`internal_queue_number: null` for a released row).

**Web (Blade/JS):**
- [`backend/public/js/staff/dashboard.js`](../backend/public/js/staff/dashboard.js), [`backend/public/js/staff/api.js`](../backend/public/js/staff/api.js), [`backend/public/js/staff/ui.js`](../backend/public/js/staff/ui.js), [`backend/resources/views/staff/dashboard.blade.php`](../backend/resources/views/staff/dashboard.blade.php) — the activation and current-patient dialogs, the intake controls, the number-less note, and the table button removed.

**Tests:** [`ExamineNowOutOfTurnTest.php`](../backend/tests/Feature/Visits/ExamineNowOutOfTurnTest.php), [`ExamineNowSessionActivationTest.php`](../backend/tests/Feature/Visits/ExamineNowSessionActivationTest.php), [`ReleasedPlaceTest.php`](../backend/tests/Feature/Visits/ReleasedPlaceTest.php), [`RoomBusyFloorTest.php`](../backend/tests/Unit/Services/Scheduling/RoomBusyFloorTest.php), and for the web dashboard [`StaffExamineNowWebTest.php`](../backend/tests/Feature/Web/StaffExamineNowWebTest.php) and [`StaffDashboardScriptTest.php`](../backend/tests/Feature/Web/StaffDashboardScriptTest.php).

**Docs:** `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` (v11, §21.20), `CLAUDE.md` §6–§7, `docs/ARCHITECTURE.md` (data-flow step 5 pointer), `docs/MedLink_MVP_User_Stories_v1.2_Addendum.md`, and this section.

### 12.9 What v11 does not change

Booking creation and placement, `booking_channel`, capacity and `is_over_capacity`, postponement, idempotency, authorization scoping, and the plain Start and Resume actions are unchanged. The open question of §7 — a gap-inserted patient's `queue_number` "at call time" — is **unchanged**: a gap-inserted patient examined out of turn releases only the place, and one examined in turn still keeps the number-less state for the life of the appointment.

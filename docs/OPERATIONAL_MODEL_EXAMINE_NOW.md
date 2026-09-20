# Operational Model Change — Auto-Advance Queue with Staff Override

**Status:** Implemented. **Date:** 2026-09-20.

## 1. Purpose

The clinic's queue used to have a "call" step: staff set an appointment to `called`, and only later — as a second, separate action — set it to `in_progress` to actually begin the consultation. In practice the two actions were almost always taken back to back, the intermediate `called` state added a click without adding a decision, and no other part of the system (numbering, capacity, Expected Time) ever depended on it existing.

This change removes the "call" step and replaces it with a **hybrid** model, decided explicitly after two candidate designs were found to conflict (see §9):

- **The queue advances itself for the ordinary case.** Completing the current patient ("End consultation") automatically admits the next eligible patient by internal ordering key — no separate action needed. Starting or resuming a session does the same for the very first patient.
- **Staff can still override, out of turn, at any time.** "Examine now" makes any eligible patient the current one directly, with an explicit confirmation if doing so would end someone else's consultation first.
- **"Did not attend" is the deliberate exception.** It frees the room but does **not** auto-advance — a no-show is judged to need a staff decision about who's next, unlike an ordinary completion.

This is a UI/workflow simplification, not a scheduling change. It touches none of: booking creation, `booking_channel` classification, the placement map, `sort_key`, the stability of an already-assigned `queue_number`, capacity or `is_over_capacity`, Expected Time derivation, postponement, idempotency, or authorization scoping. All of those are unchanged and continue to behave exactly as `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` and `CLAUDE.md` §6 describe.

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

- **`POST .../examine-now`** (`VisitStatusService::examineNow()`) locks the session, then checks for a sibling `in_progress` visit:
  - **None found:** the target visit becomes `in_progress` directly.
  - **One found, `confirm_end_current` not sent:** refused with `409 CURRENT_PATIENT_EXISTS`, carrying both patients' identity (`visit_id` and display name) so the client can show who would be affected.
  - **One found, `confirm_end_current: true`:** the existing current patient is completed (identical effect to `PATCH status=completed`, **without** triggering auto-advance below — the target visit is who becomes current, not whoever auto-advance would have picked) and the target starts, atomically, in one transaction.
- **Auto-advance** (`SessionLifecycleService::admitNextEligibleVisit()`, §3a) only ever admits when no visit is already `in_progress` — it is a no-op otherwise.

## 3a. Auto-advance

`SessionLifecycleService::admitNextEligibleVisit()` is called, under the session's existing row lock, from three places:

1. **`start()`** — after recording `actual_started_at`.
2. **`resume()`** — after transitioning `paused → open`.
3. **`VisitStatusService::updateStatus()`**, via the public `admitNextIfRoomFree()` wrapper, **only** when the status being set is `completed` — i.e. only for "End consultation", never for `no_show`, `deferred`, or any other transition.

Each call: if no visit in the session is already `in_progress`, admits the `booked`/`deferred`/(legacy)`called` visit with the **lowest internal ordering key (`sort_key`)** — never by creation order, `queue_number`, or Expected Time — setting `status = in_progress` and `started_at` (if not already set). If a visit is already `in_progress`, or none are eligible, it is a no-op.

**Deliberately not called after `no_show`.** "Did not attend" only frees the room: `current_patient` becomes `null` and nothing is auto-admitted. The Blade dashboard shows a "no patient is currently being examined — press Examine now" prompt in this state rather than hiding the current-patient card outright, so staff always have an explicit next action rather than a queue that looks stalled. This is a deliberate asymmetry: an ordinary completion is judged not to need a staff decision about who's next (the internal order already answers it), while a no-show is judged to.

Auto-advance changes no `queue_number`, no `sort_key`, and nobody else's status — it is the same "become current" transition `examine-now` performs, just automatically triggered instead of staff-chosen.

## 4. Out-of-turn examination and early patients

`examine-now` carries no eligibility check against Expected Time or queue position — it works on any `booked`/`deferred`/(legacy)`called` visit in the session, in or out of order, overriding whatever auto-advance would otherwise have chosen. This is what satisfies every part of the product goal without adding a new backend concept:

- **The current patient is early relative to their Expected Time:** staff can still press "End consultation" whenever the consultation actually ends (auto-advancing to whoever is next), or press "Examine now" on a specific patient regardless of the time — there is no time gate either way.
- **Examine another patient who is already present:** staff press "Examine now" on that patient's row directly; no ordering requirement is enforced, and doing so overrides whichever patient auto-advance would otherwise pick next.
- **Add and examine a patient who is present:** staff use the existing "add a walk-in" flow (`POST .../sessions/{sessionVisit}/visits`, unchanged), then "Examine now" on the resulting row.

No "checked-in" / "present" flag was added. `checked_in_at` remains what it already was: a schema column that exists but is not written by any patient-flow code. Staff judge presence visually, as they already did. Introducing a presence flag would have been a new domain concept outside this change's scope (CLAUDE.md §1/§6), and was explicitly declined when this design was clarified.

## 5. Backward compatibility

- **`called` stays in the `visits.status` enum and in `App\Enums\VisitStatus`.** No migration was made or is planned. A row already in `called` (from before this change, or created directly by the Filament admin panel, which is unaffected) is eligible for auto-advance exactly like `booked`/`deferred`, and still transitions normally via `examine-now` or to `no_show`/`deferred` via the generic status endpoint.
- **No schema change for the status model.** `called_at` remains a column; it simply stops being written going forward, the same way `checked_in_at` already was never written.
- **No renumbering, ever.** Neither auto-advance, `examine-now`, nor the resulting completion of a replaced current patient touches `queue_number` or `sort_key` for any visit.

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
- This document — new.

## 11. Open questions for follow-up

- Which scheduling-spec version (v6.5 or v6.10) is actually approved (§9).
- The gap-inserted `queue_number` assignment gap (§7) needs an explicit specification decision.
- `6fb6f65`'s two Expected Time bug fixes (assumed-end flooring at room-free time; keyless-key tie-breaking) are independent, real fixes not included in this change — worth evaluating and porting on their own merits regardless of how the queue-advance design question resolves.
- Whether `checked_in_at` should ever become a real, written signal is unrelated to this change and was explicitly declined for it — noted here only so it is not re-discovered as "missing" later.
- `docs/NOTIFICATION_SYSTEM_PLAN.md` on `main` does not yet document P3a (see §10) — needs reconciling with `feature/staff-web-revisions`'s copy.

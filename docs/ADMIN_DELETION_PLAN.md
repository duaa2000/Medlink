# Admin Deletion — Doctor, Clinic, Appointment(s), Specialization (+ staff, working hours): Plan and Impact Analysis

**Status: IMPLEMENTED on 2026-10-06** (on the product owner's instruction to execute the plan; §10 records what was built, where it differs from this plan, and what was verified). The text below remains the design record. **Date:** 2026-10-06 (revised the same day after the product owner's answers, see §3) · **Base:** Scheduling Spec v12, now **v14** · **Audience:** backend and admin-panel developers.

> **Numbering note.** The patient-booking-stop proposal provisionally holds v13 and §21.22, so the admin-deletion spec text was written as **v14** with its acceptance criteria in **§21.23** (the plan text below still says §21.22 in places).

Nothing here needs a schema migration. The scheduling rules are untouched **except** for one decision the product owner took (**O1-b**, §3): an admin may delete an appointment that is still part of a live queue, as an explicit exception to the never-earlier rule. That needs a **Scheduling Spec revision (v14)** — drafted in §4.10 for approval — before the *all appointments* mode is built; the *finished-sessions-only* mode needs no spec change and ships first.

---

## 0. Summary — is it only a missing button?

**No. The button is missing *and* the cascade logic does not exist.**

| Layer | What exists today | Verdict |
|---|---|---|
| Admin UI | `ClinicResource`, `DoctorResource`, `SpecializationResource`, `VisitResource` tables expose only View/Edit. No `DeleteAction`, no bulk action, no header action on any of their pages. | **Missing** |
| Deleting a single row | Every relevant model uses `SoftDeletes`. Filament's stock `DeleteAction` runs `$record->delete()` → one `UPDATE … SET deleted_at`. | Works, but for **one row only** |
| Cascade to children | The migrations declare `ON DELETE CASCADE` / `SET NULL`, but a database foreign-key action fires only on a **hard** `DELETE`. A soft delete never fires it. Nothing in `app/` walks the children. | **Missing entirely** |
| Permanent (hard) delete | Nowhere in the app. | **Missing** |
| Authorization | `DoctorPolicy::delete` and `ClinicStaffPolicy::delete` exist (admin-only). `ClinicPolicy` and `VisitPolicy` have no `delete` (an admin only passes because `ScopesToClinic::before()` returns `true` for every ability). `Specialization` has no policy at all. | **Partial / implicit** |
| Typed confirmation | Does not exist. The only three delete buttons in the whole panel (clinic staff, working-hour templates ×2) use Filament's plain "Are you sure?" modal. | **Missing** |

**What would happen if we only added the stock button to Clinic** (each point verified in the code):

1. The clinic row is soft-deleted; its sessions, appointments, templates, patient links, notifications and **staff accounts stay live**.
2. Clinic staff can still log in: `ClinicStaffAuthService::attemptLogin` checks only the staff row (`is_active`, `status`), never the clinic. Their tokens keep working until they expire.
3. `$session->clinic` becomes `null` for every surviving session (the relation's soft-delete scope hides the clinic), and `BookingService::create` dereferences it right after taking the session lock.
4. The scheduled sweeps query sessions directly and keep picking up the orphans (e.g. `sessions:complete-finished` loads `SessionVisit` with `->with('clinic')`, which is now `null`).
5. The admin dashboard keeps counting the dead clinic's appointments (`TodayOverviewWidget` queries `Visit` directly).

So the work is: **a deletion service per entity that performs the cascade explicitly (recoverable or permanent), one shared typed-confirmation action used by every delete button in the panel, and the authorization/hardening around them.**

---

## 1. What exists today (verified in the code)

| Concern | Where | Finding |
|---|---|---|
| Soft-delete convention | `Clinic`, `Doctor`, `Specialization`, `Visit`, `SessionVisit`, `ScheduleTemplate`, `ClinicStaff`, `ClinicPatient`, `SessionAdjustment`, `AdjustmentAffectedVisit`, `Notification` | All use `SoftDeletes`. Their unique indexes are scoped to a generated column `is_active = IF(deleted_at IS NULL, 1, NULL)`, so a soft-deleted row releases its unique slot (phone, session time, queue number…). `IdempotencyKey`, `DeviceToken`, `RefreshToken`, `Patient`-owned OTP rows have no soft delete. |
| FK actions | `clinics.doctor_id` CASCADE; `clinic_staff.clinic_id/doctor_id` CASCADE; `schedule_templates`, `session_visits`, `clinic_patient`, `visits`, `notifications`, `idempotency_keys` → `clinic_id` CASCADE; `session_adjustments`, `adjustment_affected_visits` CASCADE; SET NULL: `doctors.specialization_id`, `clinics.governorate_id`, `session_visits.schedule_template_id`, `visits.booked_by_staff_id`, `notifications.visit_id`, `notifications.clinic_staff_id` | Define the **intended** relationships. Used here as the specification of the cascade, never as the mechanism. |
| Restrict trap | `visits (clinic_id, clinic_patient_id) → clinic_patient` is **RESTRICT** while `clinic_patient.clinic_id → clinics` is CASCADE | Whether a hard clinic delete succeeds through the FKs alone depends on the order InnoDB walks the cascades. The permanent mode therefore deletes leaf → root **explicitly** (visits before `clinic_patient`) and a test runs it on realistic data. |
| Existing deletes | `ClinicStaffRelationManager`, `ScheduleTemplatesRelationManager`, `EditScheduleTemplate` (`DeleteAction`); `ScheduleTemplateService::delete` (staff API) | The **only** delete buttons in the admin panel. Plain soft delete of one row, no typed confirmation. Patients and governorates have no delete at all. |
| Token storage | Sanctum `personal_access_tokens.tokenable_type` and `device_tokens.owner_type` hold the **morph alias** (`clinic_staff`, registered in `AppServiceProvider`); `refresh_tokens.tokenable_type` holds the **FQCN** (`App\Models\ClinicStaff`, written by `ApiTokenService`) | Revoking a staff member's access must handle both spellings — §4.5. |
| Locking convention | `BookingService`, `VisitStatusService`, `ExamineNowService`, `PostponementService`, `SessionLifecycleService`: **session row first**, then visit | Deletion takes compatible locks (§4.3). |
| Realtime | `SseTicketService` (60 s ticket), streams capped at 120 s (`config/realtime.php`) | A deleted clinic's open stream dies by itself within two minutes. |
| Tests | Livewire-based (`Livewire::actingAs($user)->test(Page::class)`), `RefreshDatabase` | New tests follow the same style. |

---

## 2. Risks that shape the design

| # | Risk | Consequence if ignored | Answer in this plan |
|---|---|---|---|
| R1 | Soft delete does not cascade | Orphans, live logins for a deleted clinic, 500s on `$session->clinic` | One deletion service per entity; explicit leaf → root cascade (§4.2) |
| R2 | Deleting an appointment **removes a place from the queue** | A cancelled / no-show / completed row still *reserves one consultation duration* in the Expected-Time cascade (Spec §8.3.2, §12.2a); a gap-insertion row *pushes* everyone behind it later. Dropping the row pulls them earlier — against the never-earlier rule (§12.6, §13) | *Finished sessions only* is safe and needs no spec change. *All appointments* is the owner-approved admin exception **O1-b**, bounded by the v14 text in §4.10 and announced to clients through the existing queue-recalculated event. Whole-clinic deletion is safe: the queue disappears entirely |
| R3 | Concurrent booking / provisioning during a deletion | A booking lands in a session being deleted; `SessionProvisioner` inserts a fresh live session for a clinic being deleted | Lock order + provisioner guard (§4.3, §4.7) |
| R4 | Authentication artefacts outlive the staff row | Sanctum / refresh / FCM tokens of deleted staff | `StaffAccessRevoker`, both token spellings (§4.5) |
| R5 | Filament's `DeleteBulkAction` processes records one by one and reports *partial* success without saying why | A bulk delete that silently skips appointments | Custom bulk action with an **explicit** scope choice and an exact report ("deleted X, kept Y because their session is still open") (§4.4) |
| R6 | The typed word enforced only in the browser | Bypassable by replaying the Livewire call | The confirmation field is a **validated form field** of the action modal — validated on the server before the action runs (§4.1) |
| R7 | Raw joins ignore soft deletes (`Patient\VisitController::index` joins `session_visits` directly) | A trashed session could leak a visit | Cascade deletes both; plus a one-line hardening (§4.7) |
| R8 | The impact summary renders record text inside a modal | Stored XSS | Counts only + escaped Blade; no `HtmlString` built from record data (§4.1) |
| R9 | Specialization soft delete leaves `doctors.specialization_id` pointing at a trashed row | Doctor with a dangling reference | Explicit detach (§4.6) |
| R10 | **Permanent deletion is irreversible** | A mis-click destroys patient and booking history | Soft is the preselected type; permanent is a separate, red-flagged choice; same typed phrase; the modal shows exact counts; one log line per deletion (§4.1, §4.6). A client cannot pick the mode by tampering: the value is allow-listed on the server |

---

## 3. Decisions

### Answered by the product owner (2026-10-06)

| # | Decision |
|---|---|
| **D1** | **Both deletion types are available**, chosen in the delete modal: **Delete (recoverable)** — soft delete, the default and preselected — and **Delete permanently** — physical removal. |
| **D2** | Deleting a **doctor** cascades to all the doctor's clinics (each through the full clinic cascade) and their staff accounts. |
| **D3** | Deleting a **specialization** is allowed; its doctors stay and become "no specialization" (`specialization_id` → NULL). |
| **D4** | The admin chooses the **scope** when deleting appointments: **finished sessions only** or **all appointments** (§4.4). |
| **O1** | For an appointment still in an `open`/`paused` session the answer is **O1-b: immediate deletion as an explicit admin exception** — the row is removed at once and its place disappears (Spec revision v14, drafted in §4.10). Options O1-a (cancel in place) and O1-c (finished only) were declined. |
| **D5** | A clinic with a session running right now: **warn, do not block** (the modal says "N running session(s), M appointments in progress"). |
| **D6** | Patients holding upcoming bookings in a deleted clinic are **not notified** (the modal shows the count). |
| **D7** | **No restore UI.** Soft delete keeps the data; one shared `deleted_at` per cascade makes a later restore tool possible. |
| **D8** | The typed confirmation applies to **every deletion in the admin panel** — so the three existing buttons (clinic staff, working-hour templates in the relation manager and on its edit page) are upgraded too (§4.8). *Interpretation to confirm:* "every deletion" means every deletion **in the admin panel**; the clinic's own web dashboard and the Flutter app (e.g. a secretary deleting a working-hour template through the staff API) are different interfaces and are not changed by this plan. |

### Pending approval — the v14 text

**O1-b needs the Scheduling Spec to say so before code.** Why: an appointment in a live session holds a **place** in the queue. Removing the row removes the place — a gap-insertion appointment (which pushed everyone behind it later) vanishes and those patients' Expected Times are recomputed **earlier** than the time they were shown. Spec §12.6/§13 forbid that, and CLAUDE.md §7 forbids guessing a queue rule. The principle is approved; **the exact consequences (S1–S6) are drafted in §4.10 and need a yes** — in particular S3 (an appointment *in the room* cannot be deleted), which is a safeguard added by this plan, not something the owner has asked for. Phases 1–6 do not depend on it.

---

## 4. Design

### 4.1 Shared building blocks (admin panel)

```
app/Enums/DeletionMode.php                          Soft | Permanent   (string-backed: 'soft', 'permanent')
app/Filament/Support/DeletionConfirmation.php       const PHRASE = 'Delete'; fields(): array  (mode radio + confirmation input)
app/Filament/Actions/ConfirmedDeleteAction.php      extends Filament\Actions\DeleteAction
app/Filament/Actions/ConfirmedBulkDeleteAction.php  extends Filament\Actions\BulkAction   (appointments only)
resources/views/filament/deletion/impact.blade.php  escaped list of impact counts
```

* **`deletion_type`** — a required radio, options *Delete (recoverable)* (default) and *Delete permanently* (red helper text: "This cannot be undone"). Validated on the server with `Rule::enum(DeletionMode::class)`; any other value is refused. Hidden or tampered in the browser makes no difference.
* **`confirmation`** — a required `TextInput` with `Rule::in([DeletionConfirmation::PHRASE])`. Laravel's `in` is an exact, **case-sensitive** string comparison with no trimming, so `delete`, `DELETE`, `Delete ` and `Delet` are all refused. It applies to **both** deletion types and to **every** delete button. Validated by Livewire on the server when the modal form is submitted; a call replayed without it fails validation (R6). `autocomplete(false)`; pasting stays allowed (accessibility).
* **`ConfirmedDeleteAction`** — one subclass of `DeleteAction` so no resource repeats the modal: danger styling, heading, the impact view as modal content, the two fields above, and the submit label "Delete". Callers pass `->using(fn ($record, DeletionMode $mode) => $service->delete($record, $mode, $admin))` and `->impact(fn ($record) => $service->impactOf($record))`. Authorization is Filament's own `can('delete', $record)` against the policy, re-checked on every Livewire call.
* **`impact.blade.php`** — renders `array<string,int>` (label → count) with `{{ }}` only. **No record text is interpolated into the modal** — counts and a fixed sentence — so there is nothing to inject (R8).
* Admin-panel copy stays **English**, like every other label in the panel.

### 4.2 Deletion services (the single authoritative place)

```
app/Services/Deletion/ClinicDeletionService.php
app/Services/Deletion/DoctorDeletionService.php
app/Services/Deletion/SpecializationDeletionService.php
app/Services/Deletion/VisitDeletionService.php
app/Services/Deletion/ClinicStaffDeletionService.php
app/Services/Deletion/ScheduleTemplateDeletionService.php
app/Services/Deletion/StaffAccessRevoker.php
app/Exceptions/Deletion/DeletionRefusedException.php     (message shown to the admin; no internals)
```

Each service exposes `delete(Model, DeletionMode, User $actor)` and `impactOf(Model): array`. The `User $actor` is an explicit parameter (not `auth()` inside the service) so the log line is testable. Pages and actions stay thin: authorise, delegate, report.

**One definition of the cascade, two ways to apply it.** Each step is written once as a query; a private `remove(Builder $query, DeletionMode $mode)` applies it: **Soft** → `$query->update(['deleted_at' => $at])` with one shared `$at = now()` for the whole cascade (skips rows already trashed, so a child deleted last month keeps its original `deleted_at`); **Permanent** → `$query->withTrashed()->forceDelete()` (also removes children trashed earlier — a permanent deletion leaves nothing behind). Neither fires model events; that is fine (the `Visit::saving` hook only clears `queue_number` on status/place changes, and these rows are leaving the queue entirely).

**`ClinicDeletionService::delete(Clinic, DeletionMode, User)`** — one `DB::transaction(…, attempts: 3)` (Laravel retries a deadlock):

| Step | Query (set-based, never a per-row loop) | Why this position |
|---|---|---|
| 1 | `Clinic::lockForUpdate()->find($id)`; if missing or trashed → **return** (idempotent: a double click or replay is a no-op and never rewrites `deleted_at`) | Serialises two admins |
| 2 | `SessionVisit::where('clinic_id')->orderBy('id')->lockForUpdate()->pluck('id')` | Waits for any in-flight booking/status change (they hold a session lock first); ascending order so two deletions cannot deadlock each other |
| 3 | `AdjustmentAffectedVisit` (by the clinic's sessions' adjustments **and** by the clinic's visits) | Leaf |
| 4 | `SessionAdjustment` of those sessions | Leaf |
| 5 | `Notification::where('clinic_id')` | The clinic's ledger rows |
| 6 | `Visit::where('clinic_id')` | Appointments of every status, vacated and released places included — the whole queue goes. **Must precede step 9** (RESTRICT trap) |
| 7 | `SessionVisit::where('clinic_id')` | Sessions |
| 8 | `ScheduleTemplate::where('clinic_id')` | Working hours |
| 9 | `ClinicPatient::where('clinic_id')` | The *link* between a patient and this clinic. **Patients themselves are never deleted** (global, may belong to other clinics) |
| 10 | `IdempotencyKey::where('clinic_id')->delete()` | No soft delete on that table; ephemeral (24 h) — removed in both modes |
| 11 | `StaffAccessRevoker::revokeAllFor(clinic staff ids)` | Tokens (§4.5) — in both modes |
| 12 | `ClinicStaff::where('clinic_id')` | Staff logins; the `is_active` generated column becomes NULL, so `attemptLogin` can no longer find them |
| 13 | the clinic row itself | Root |
| 14 | `DB::afterCommit` → `Log::info('admin.deletion', [...])` | Only after a successful commit |

* The clinic's settings (fee, durations, window, notes…) are columns on the clinic row and go with it; **no separate "settings" table exists**.
* Query count is constant (≈ 15 statements) regardless of how many sessions/appointments exist — a tested guarantee (§6).
* The FK actions are a **safety net only**: every table is emptied explicitly, in an order that never relies on a cascade or trips the RESTRICT.

**`DoctorDeletionService`** — transaction; lock the doctor; for each clinic (ascending id) run the clinic cascade body in the same mode; then `ClinicStaff::where('doctor_id')` (any row still pointing at the doctor); then the doctor. Frees the `phone` unique slot. `impactOf` aggregates the clinics' impact and adds the clinic count.

**`SpecializationDeletionService`** — transaction; lock; `Doctor::where('specialization_id')->update(['specialization_id' => null])`; then the specialization (soft or forceDelete). `impactOf` = number of doctors that lose their specialization.

**`ClinicStaffDeletionService`** (D8) — transaction; `StaffAccessRevoker` for that member; soft: trash the row; permanent: `visits.booked_by_staff_id` and `notifications.clinic_staff_id` set to NULL explicitly, then forceDelete. Impact: "N appointments booked by this member keep existing".

**`ScheduleTemplateDeletionService`** (D8) — soft: trash the row (sessions already generated keep their own snapshotted capacity — the existing behaviour, unchanged); permanent: `session_visits.schedule_template_id` set to NULL explicitly, then forceDelete. Impact: "N sessions generated from it are kept".

### 4.3 Concurrency

* Lock order in deletion: **clinic → sessions (ascending id)**. Booking, status changes, examine-now, postponement and lifecycle writes lock **session → visit** and never lock the clinic, so there is no lock cycle with them. A booking that started first finishes first (deletion waits on its session lock); a booking that starts after the commit gets `findOrFail` → not found (the session is gone), not a 500.
* `PostponementService` locks two sessions; if it interleaves with the ascending lock it can deadlock — InnoDB aborts one side and `DB::transaction(…, 3)` retries the deletion. Accepted and tested at unit level (no flaky multi-process test).
* Two concurrent deletions of the same clinic: the second waits on the clinic lock, finds it gone, returns (idempotent).

### 4.4 Appointments — D4 and O1

The appointments list gets a row action (single) and a bulk action (`ConfirmedBulkDeleteAction`, not Filament's `DeleteBulkAction` — R5). Both use the same modal fields (`deletion_type`, `confirmation`); the bulk modal adds a third required radio **`scope`** (allow-listed): *Finished sessions only* (default) | *All appointments*.

**Finished sessions only (specified, ships first).** An appointment qualifies when its session's status is `completed` or `cancelled` — nothing else. `VisitDeletionService` locks the involved sessions in ascending id, then re-checks every record under the lock.
* **Single:** if it qualifies → delete it (soft: it and its `adjustment_affected_visits`; permanent: those rows physically, and `notifications.visit_id` set NULL explicitly). If it does not (live session) → until phase 7 it is refused with "This appointment belongs to a session that is still open."; from phase 7 the row action deletes it too, with the live-queue warning in the modal (§4.4 "All appointments"), because a single appointment has no scope to choose — the confirmation itself is the choice.
* **Bulk, scope = finished only:** deletes the qualifying ones and **keeps the rest**, and says so exactly: "Deleted 37 appointments. Kept 5: their session is still open." — an explicit filter chosen by the admin, never a silent skip. The modal's impact view shows the same two numbers *before* confirming.
* Selection capped (default 200, a named constant); ids are bound parameters; one transaction.
* Soft mode leaves the appointment's notification rows alone (ledger with a unique `dedupe_key`; the 90-day prune removes them).
* No other appointment is touched: `queue_number`, `sort_key`, `is_over_capacity` (write-once, Spec G2) and `requested_slot_time` of every other row stay byte-identical — asserted by tests.
* Refusals are `DeletionRefusedException` → a Filament notification; no stack trace, no ids beyond counts.

**All appointments (O1-b — built after the v14 text of §4.10 is approved).** The `scope` radio gains *All appointments*. The qualifying rule of "finished only" is replaced by: every selected appointment is deleted **except** those in the room (`in_progress`, S3). Mechanics:
* Locks: the involved sessions in ascending id (same order as everywhere), then the rows — one transaction.
* Before the transaction, for every **live** session in the selection, `RealtimeNotifier::snapshotExpectedTimes($sessionId)`; in `DB::afterCommit`, `queueMayHaveShifted($session, $before)` — the existing, generic diff that already reports earlier **and** later moves, so staff and patient screens refresh through the events they already handle. Nothing new is invented for clients.
* The impact view, shown before confirming, gives: appointments to delete · of which in **live** sessions (with the sentence "Patients behind them may be shown earlier times.") · kept because the patient is in the room.
* The report after: "Deleted 42 appointments (5 in live sessions). Kept 1: the patient is in the room."
* Soft and permanent both apply as in §4.2; a deleted appointment's `adjustment_affected_visits` follow it.

### 4.5 `StaffAccessRevoker`

Given a set of clinic-staff ids, in the same transaction: delete their Sanctum rows (`tokenable_type = (new ClinicStaff)->getMorphClass()`, the alias), set `revoked_at` on their `refresh_tokens` (`tokenable_type = ClinicStaff::class`, the FQCN `ApiTokenService` writes), and delete their `device_tokens` (`owner_type` alias) so FCM stops targeting a deleted account. One class, the one place that knows the two spellings. Used by the clinic, doctor and staff deletions, in both modes.

### 4.6 Authorization and logging (defence in depth)

* `Doctor`: `DoctorPolicy::delete` already exists (admin-only). `ClinicStaff`: `ClinicStaffPolicy::delete` already exists.
* `Clinic` / `Visit` / `ScheduleTemplate`: admins pass through `ScopesToClinic::before()`; **note** that `ScheduleTemplatePolicy::delete` also lets *clinic staff* delete templates (the staff API) — unrelated to the admin panel, and unchanged. Staff and patients have no `delete` ability on `Clinic`/`Visit` (missing method ⇒ denied); tests assert it rather than adding dead methods.
* `Specialization`: **add `SpecializationPolicy`**, registered in `AuthServiceProvider`, mirroring `DoctorPolicy` (admin-only, `before()` denies non-`User` principals), so the authorization surface stays reviewable in one place. It must implement *all* abilities Filament asks for (`viewAny`, `view`, `create`, `update`, `delete`), otherwise registering it would deny admins existing screens — covered by the existing `SpecializationResourceTest`.
* There is **no API endpoint and no route** for deletion; clinic staff and patients (Flutter / Blade) cannot reach any of it.
* **Logging:** one structured `Log::info('admin.deletion', ['entity' => 'clinic', 'id' => …, 'mode' => 'soft|permanent', 'actor_id' => …, 'counts' => [...]])` per deletion. No names, phones, addresses or notes (medical/PII). No new table (Spec §19 requires no audit trail; this is operational logging only).

### 4.7 Hardening of surrounding code (needed so deleted data really disappears)

1. **`SessionProvisioner::ensureSessionFor`** — inside its existing *creation* transaction (the rare path; the hot read path stays lock-free) take `Clinic::lockForUpdate()` and abort if the clinic is gone/trashed, so a poll racing a deletion cannot create a live session for a deleted clinic (R3).
2. **`Patient\VisitController::index`** — add `session_visits.deleted_at IS NULL` to the raw join (R7). One line; optional, but it is the only raw join on a soft-deleted table.
3. Nothing needed for staff login or Sanctum: once the staff rows are trashed or gone, `attemptLogin` no longer finds them, and §4.5 removes their token rows anyway. "Old token → 401" is asserted by a test (§6) rather than assumed.

### 4.8 Upgrading the existing delete buttons (D8)

The three stock `DeleteAction`s — `ClinicStaffRelationManager`, `ScheduleTemplatesRelationManager`, `EditScheduleTemplate` — become `ConfirmedDeleteAction` bound to `ClinicStaffDeletionService` / `ScheduleTemplateDeletionService`. An architecture test (§6) then forbids any stock `DeleteAction`, `DeleteBulkAction`, `ForceDeleteAction` or `ForceDeleteBulkAction` under `app/Filament` outside `ConfirmedDeleteAction` itself, so a future delete button cannot skip the confirmation.

### 4.9 Documentation

* `docs/ARCHITECTURE.md` — new "Admin deletion" section: the two deletion types, the cascade, who may do it, what is and is not deleted (patients are never), the appointments rule, why a raw `->delete()` / `->forceDelete()` on Clinic/Doctor is forbidden.
* `CLAUDE.md` — one bullet: deletion goes through `App\Services\Deletion\*` only, behind the typed confirmation; plus the §6 invariant bullet for the v14 admin exception (S1–S6).
* `STAFF_API_DOCS.md` / `PATIENT_API_DOCS.md` — one line each: after an admin deletes a clinic its staff tokens answer `401` and its appointments disappear from the patient list; an appointment deleted by an admin disappears from the queue and later Expected Times may recompute earlier.
* Scheduling Spec: **v14** (§4.10) — a new §11b, a clause in §12.6/§13, a clarification in §8.5 and §21.22 acceptance criteria, plus the change-log row. Written at approval time, like v11 and v12.

### 4.10 Proposed Scheduling Spec v14 — "Admin deletion of an appointment in a live queue" (for approval)

*Draft wording — it becomes the spec only when approved. The product owner has approved the principle (O1-b); S1–S6 are the consequences this plan derived from reading the engine, and need a yes (or edits).*

| # | Rule | Why / what the code does |
|---|---|---|
| **S1** | A System Admin may delete an appointment of a session that is `open` or `paused`, from the admin panel only, after the typed confirmation. The deletion is a **data removal, not a cancellation**: it is not a status transition, releases no number "to the place" (the place no longer exists), and records no actor. | Distinct from §11 (cancellation/no-show keep the row as a vacated place). Staff and patients have no such operation. |
| **S2** | **Exception to §12.6 and §13, scoped to this action.** The removed appointment's place disappears. A canonical position becomes an **unclaimed** map position again (it can be claimed by the next booking, with that position's number, §8.4); a gap-insertion key simply ceases to exist. Appointments behind it are **not** renumbered or re-keyed, but their **derived** Expected Time is recomputed on the next read and **may be earlier** than the time shown before. No other deletion, cancellation, no-show, delay or override has this effect. | Expected Time is derived, never stored (§12.7, F5), so nothing is rewritten; the exception is only that the recomputation is allowed to go earlier for this one admin action. |
| **S3** | An appointment with status `in_progress` (the patient is in the room) is **never deleted** by this action — it is skipped and reported. | Deleting it would drop the room-busy floor (`roomBusyUntil`, §12.2a) mid-consultation and orphan the session's "current patient". *Safeguard added by this plan — veto if you disagree.* |
| **S4** | **Clients are told.** After commit, the session's queue is re-diffed and every appointment whose Expected Time changed is announced through the existing queue-recalculated event (the same path any booking or cancellation uses). | `RealtimeNotifier::snapshotExpectedTimes` / `queueMayHaveShifted` already handle earlier moves. |
| **S5** | **Gap cap (§8.5).** A deleted gap-insertion key no longer counts toward the 3-per-gap cap: the cap counts the keys that exist. | The cap is computed from the session's existing rows; a removed row is not there to count. (Cancellation/no-show/postponement still count, unchanged.) |
| **S6** | **Capacity and history.** The live `over_capacity_count` is recomputed from the remaining active appointments. `visits.is_over_capacity` of every other appointment is untouched (write-once, G2); `queue_number`, `sort_key`, `requested_slot_time` and `accumulated_delay_seconds` of everyone else are untouched. Patients are not notified (D6). | Same invariants §18 / §20.3 as today. |

Acceptance criteria to add as **§21.22**: deleting a live canonical appointment frees its position and number for the next booking; deleting a live gap insertion lets later Expected Times recompute (possibly earlier) and sends one queue-recalculated event; nobody is renumbered or re-keyed; `in_progress` is refused; `is_over_capacity` of the others is unchanged; the 3-per-gap cap counts existing keys only; staff/patient principals cannot invoke it.

---

## 5. Implementation order (simplest → riskiest, each step shippable and tested)

| Phase | Work | Why here |
|---|---|---|
| 0 | Approve the **v14 text (§4.10, S1–S6)**; confirm the D8 interpretation | Blocks only the *all appointments* mode (phase 7) and the D8 scope |
| 1 | `DeletionMode`, `DeletionConfirmation`, `ConfirmedDeleteAction`, impact view, `DeletionRefusedException`, `StaffAccessRevoker` + tests | Shared plumbing |
| 2 | **Specialization** (service, policy, action) | Smallest; proves the pattern and both modes end to end |
| 3 | **Clinic staff** and **working-hour templates** (replace the three existing buttons) | Small; exercises the revoker and the SET NULL cases |
| 4 | **Appointments** — single + bulk, *finished only* | Contains the only queue-invariant risk; isolated from the cascade |
| 5 | **Clinic** (cascade, list-row + view-page + edit-page action, provisioner guard) | The core cascade |
| 6 | **Doctor** (composes the clinic cascade; list-row + view + edit) | Reuses phase 5 |
| 7 | **Spec v14** written into `SCHEDULING_ALGORITHM_SPECIFICATION.md` (+ `CLAUDE.md` §6 bullet), then the *All appointments* scope (§4.4) with its tests | Only after the v14 text is approved |
| 8 | Docs, architecture test, full regression run | Closing |

Placement: row action next to View/Edit **and** a header action on the View/Edit pages (Clinic, Doctor); row action + bulk for Appointments (that resource has no View page); row action for Specialization. After success the admin is redirected to the resource's list.

---

## 6. Test plan

All Livewire/feature tests, `RefreshDatabase`, run inside the container (`docker exec medlink_app sh -c "cd /var/www && php artisan test <path>"`).

**Shared / confirmation (every delete button)**
* Wrong phrases refused with a validation error and the record intact: `''`, `delete`, `DELETE`, `Delete ` , ` Delete`, `Delet`, `Delete!`; exact `Delete` accepted — for **each** of the six delete buttons and for both deletion types.
* Replaying `callAction('delete')` with no/empty `confirmation`, or with `deletion_type` = `'foo'`/missing, is refused (server-side enforcement, R6, R10); the default selection is *Soft*.
* Guest, clinic-staff principal and patient principal cannot reach the actions; `Gate` denies `delete` on Clinic/Visit/Specialization/Doctor for them.
* A clinic whose address is `<script>alert(1)</script>` renders escaped in the modal.
* Architecture test: no stock delete/force-delete action under `app/Filament` outside `ConfirmedDeleteAction`; no `DB::raw`/`selectRaw` with interpolation under `app/Services/Deletion`.

**Clinic — soft**
* Full-cascade fixture: clinic A (3 templates; sessions open / started+in-progress / completed; appointments in every status incl. vacated and released places; adjustments + affected rows; 2 staff with Sanctum, refresh and device tokens; 3 patient links; notifications; idempotency keys) and a second clinic B of the same shape sharing one patient with A.
* A's rows are all trashed **with the same `deleted_at`**; B is untouched (counts and `updated_at`); patients not deleted; A's idempotency keys gone.
* A's old staff token → `401` on a staff endpoint; staff login refused; patient discovery and the patient appointment list no longer show A; the dashboard counts drop.
* Idempotent: a second delete is a no-op and rewrites no `deleted_at`; a child trashed earlier keeps its earlier `deleted_at`.
* Rollback: a forced failure in the middle of the cascade leaves **everything** (rows and tokens) untouched.
* Statement count is the same for 1 and 200 appointments.
* A booking against a deleted session is refused (not found), not a 500; `SessionProvisioner` refuses to create a session for a deleted clinic.
* `impactOf` reports running sessions and in-progress appointments (D5).

**Clinic — permanent**
* Every table has **zero** rows for clinic A afterwards — including rows that were already soft-deleted under it — with no integrity error on the RESTRICT path (realistic data with vacated visits and patient links); B untouched; patients survive; tokens gone.

**Doctor** — soft and permanent: two clinics cascade; another doctor's clinics untouched; the specialization untouched; the phone can be reused by a new doctor afterwards.

**Specialization** — soft and permanent: doctors detached (still exist, `specialization_id` NULL), `GET /specializations` excludes it, the doctor profile resource renders without one.

**Clinic staff / templates (D8)** — typed phrase required; staff deletion revokes all three kinds of token (alias and FQCN spellings); permanent staff deletion leaves `visits.booked_by_staff_id` NULL and the visits intact; template deletion (soft and permanent) keeps generated sessions with their snapshots (`schedule_template_id` NULL after permanent).

**Appointments** — matrix: every visit status × session `open`/`paused`/`completed`/`cancelled`; *finished only* bulk with a mixed selection deletes exactly the qualifying ones, keeps the rest, and the report numbers match; the impact view's numbers match the result; cap enforced; other appointments' `queue_number`, `sort_key`, `is_over_capacity`, `requested_slot_time` unchanged; permanent mode sets `notifications.visit_id` NULL and removes affected-visit rows.

**Appointments — all appointments (v14, S1–S6)** — a live canonical appointment deleted → its position and number are claimable by the next booking and nobody else is renumbered or re-keyed; a live gap insertion deleted → the appointments behind it recompute (assert at least one moves **earlier**) and exactly one `SessionQueueRecalculated` is dispatched listing only the changed ones; an `in_progress` appointment in the selection is kept and reported; the 3-per-gap cap counts only existing keys after the deletion; `over_capacity_count` drops while every other `is_over_capacity` stays; nothing is dispatched when the transaction rolls back; staff and patient principals cannot invoke the action; mixed selection (closed + live + in-room) reports the three numbers correctly.

**Regression** — must stay green: `ClinicResourceIntegrationTest`, `DoctorClinicRelationTest`, `DoctorResourceAccessTest`, `SpecializationResourceTest`, `VisitResourceImmutableFieldsTest`, `ScheduleTemplateResourceTest`, `ClinicStaffManagementTest`, `Booking/*`, `Sessions/*`. Then the full suite once at the end (≈ 28 min, `run_in_background`; known unrelated failures are listed in the project notes).

---

## 7. Explicit non-goals

No migration · no new column or table · no restore UI and no "trashed" list · no audit table · no API endpoint · no change to any API contract (only the documented behaviour of a queue after an admin deletion) · no deletion of patients · the clinic web dashboard and Flutter app deletes unchanged · no scheduling-spec change before the v14 text is approved.

## 8. Observed while investigating — not part of this plan

* `VisitResource` → `EditVisit` lets an admin set any status (including `cancelled`) directly, without the session row lock or the capacity/queue services. Pre-existing; relevant only because it is the one path that can already vacate a place from the admin panel.
* `backend/ting('patients');q` is a tracked 16 KB file that looks like an accidental commit.

## 9. Definition of done

v14 text approved and written into the spec · services + shared actions + policy · tests in §6 passing (reported with actual output) · docs in §4.9 updated · the `git diff` reviewed for stray debug code · handover listing changed files, checks run and remaining risk.

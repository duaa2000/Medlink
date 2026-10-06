# Mobile Staff API & SSE — Parity Change Log

**Status:** v11 (2026-10-05) — staff-app changes **required** (see §3a) · 2026-09-22 parity audit — no gaps · **Date:** 2026-10-05 (v11), 2026-09-22 (audit) · **Audience:** Flutter clinic-staff app developers

---

## 1. Purpose

This is a **delta document**, not a full contract. It records (a) the outcome of the 2026-09-22 web/mobile parity audit for the Staff (clinic doctor/secretary) surface — no gaps — and (b) **since 2026-10-05, the v11 change to "Examine now", intake controls and the queue listing, which the staff app must adopt** (§3a for the rules, §4–§6 for the endpoint, event and breaking-change detail, §8 for the deploy step, §12 for the golden scenarios that web and mobile are both tested against). The web Blade dashboard remains the product reference; this file exists so mobile developers don't have to diff route files to find out what changed.

**Start with §3a.** The patient-app counterpart of v11 is [`MOBILE_PATIENT_API_SSE_CHANGES.md`](./MOBILE_PATIENT_API_SSE_CHANGES.md), maintained separately.

For the full contract (updated for v11), keep using:

- [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) — REST contract
- [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md) — real-time events
- [`LIVE_DELAY_SSE_BROADCASTING.md`](./LIVE_DELAY_SSE_BROADCASTING.md) — live delay tick mechanics
- [`API_staff_clinic_login_DOCS`](./API_staff_clinic_login_DOCS) — auth (login, refresh, logout)

## 2. Audit method

*(This section describes the 2026-09-22 audit only.)* Staff web capabilities were enumerated from `backend/routes/web.php` (Blade pages) and `backend/routes/web/staff-api.php` (the session-authenticated JSON API those pages call), then matched one-for-one against the mobile surface in `backend/routes/api.php`, `backend/routes/api/v1.php`, `backend/routes/api/v1/staff.php`, and `backend/routes/api/v1/staff-events.php`. `backend/routes/web/staff-api.php` explicitly re-mounts the same `Api\V1\Staff\*` controllers the mobile routes use, rather than reimplementing anything — so this audit largely confirmed architecture already in place rather than finding drift.

## 3. Result of the 2026-09-22 audit: no gaps found

**The Staff mobile API is already a strict superset of the Staff web API.** Every capability available on the web dashboard — auth, `/me`, clinic settings view/edit, schedule template CRUD, sessions-by-date, session Start, pause/resume, cancel-day, postpone (single and group, same-day and different-day), add walk-in/manual visit with the over-capacity warn-and-confirm flow, examine-now, visit status transitions (`deferred`/`completed`/`no_show`/cancelled), visit cancel, patient search/detail, notifications history, and SSE ticket-mint + stream — is present under `/api/v1/staff/*` using the identical controller, Service, Form Request, and Policy as the web route. No route, field, or authorization rule needed to be added, and that audit required no code change. *(v11, below, is a behaviour change to endpoints that already existed on both surfaces — not a parity gap.)*

The one asymmetry found (`POST /api/v1/staff/device-tokens`, FCM push-token registration) has **no web counterpart**, but that is correct: a browser tab has no device token to register, so this is mobile-only by design, not a missing web feature and not a parity gap in mobile's favor requiring any action.

Role (`doctor` vs `secretary`) is confirmed display-only everywhere — every Policy checked (`SessionVisitPolicy`, `ClinicPolicy`, `ScheduleTemplatePolicy`, `VisitPolicy`, `ClinicPatientPolicy`) authorizes on clinic scope only, identically for both roles, on both surfaces.

## 3a. v11 (2026-10-05) — "Examine now" out of turn, session activation, and intake controls

**What changed, in one paragraph.** `POST /api/v1/staff/visits/{visit}/examine-now` (web mount: `POST /staff/api/visits/{visit}/examine-now`) is now implemented by `ExamineNowService`. In one transaction, under the session's row lock, it (1) refuses a visit that is not waiting (`booked`/`deferred`/legacy `called`) with `409 INVALID_STATUS_TRANSITION`; (2) checks the **session state** and asks for confirmation when the session is not running; (3) asks for confirmation when another patient is already `in_progress` (`CURRENT_PATIENT_EXISTS`, unchanged); and then, in order, (4) starts or resumes the session **without admitting anyone**, (5) ends the current patient (`completed`), (6) makes the target `in_progress` — and, **if the target goes ahead of anyone still waiting, releases the target's own place and number**. Nothing else is renumbered or re-keyed, and nobody is pulled forward. Waiting appointments the consultation overlaps are pushed **later** (never earlier). The web home page also gained a pause/resume control for intake *(removed again on 2026-10-06 — see item 5; the endpoints are unchanged)*.

**Where the contract is.** `STAFF_API_DOCS.md` §8.1a (the endpoint), §7.3 rules 2–5, 8 and 9 and "Examined out of turn — the room-busy floor" (the listing and the reference case), §7.4 (intake controls), §7.8 (Start), §8.1 (the `deferred` refusal); `STAFF_SSE_DOCS.md` §7.1–§7.3.

### Client rules checklist

Web and Flutter must behave identically; **all rules are enforced on the server**. Check the app against each:

1. **`examine-now` success (`200`)** returns `data.visit` (the same `StaffVisitResource` as everywhere) and `data.session { id, status }`. For a patient examined out of turn the visit is `status: "in_progress"` with `queue_number: null`, `internal_queue_number: null`, `expected_time: null` and `started_at` set. Nothing in that shape is new — the *values* are.
2. **`GET /sessions/{id}/visits` (queue listing).** `current_patient` is unchanged. **Ordering:** a released row is listed **after everyone who has a position** (like a row with no key) and reports `internal_queue_number: null` — the row still carries its old key internally, which the next booking may share, so reporting it would show two appointments at one position. Everyone else stays in `internal_queue_number` order. `queue_number` is `null` for: an unnumbered insertion, a vacated (cancelled / no-show / postponed-away) row, and a **released** patient, in the room or completed. **Sort nulls last; never assume `internal_queue_number` is non-null.**
3. **Do not pre-gate the button on `is_started`** (or on the session `status`, or `can_start`). Show "Examine now" on **every waiting appointment**, call the endpoint, and answer its `409`s. **Build every dialog from `details`** — the names and `required_action` — never from local state. **A server that asks again for something already confirmed must not trap the UI in a dialog loop:** stop, re-fetch, show the error. A paused session with a patient in the room is **one** dialog and one retry with **both** flags (`confirm_session_activation` and `confirm_end_current`); never send the activation flag alone in that case (the server rolls everything back and answers `CURRENT_PATIENT_EXISTS`). The `422` for "before the planned start" is not a confirmation — show an inline error naming `details.planned_start_at`.
4. **Render number-less rows by status.** Waiting (`booked`/`deferred`/`called`) + null number ⇒ "the number is assigned when called". `in_progress` or `completed` + null `queue_number` + null `internal_queue_number` ⇒ **examined out of turn**: show a dash, optionally a short note. Vacated rows (`cancelled`, `no_show`) ⇒ just a dash. Never show the "assigned when called" wording for an `in_progress` or `completed` visit.
5. **Intake controls (pause / resume).** *(Update 2026-10-06: the web home page no longer shows them — a product decision that changes nothing for the mobile app. The endpoints, rules and copy below are unchanged and still describe how the mobile control should behave.)* The web home page showed them top-left, above the current-patient card, using the endpoints the mobile app already has: `POST /sessions/{id}/pause` (`open → paused`) and `POST /sessions/{id}/resume` (`paused → open`). Show the control **only while the session is running** (`is_started` and `status` `open` or `paused`); take the label from the server's `status`, never a local toggle. **Pause asks for confirmation first**, because it blocks every new booking (patient and staff) and the interruption is added to the delay at resume. **Resume needs no confirmation** and auto-admits the next waiting patient if the room is free. A repeat is refused `409 SESSION_NOT_ACTIVE`: re-fetch, do not retry.
6. **Examine only through `examine-now`.** Never `PATCH …/status` with `in_progress` — it has returned `422` since 2026-09-20. The web removed its "Examine now" button from the appointments *table* for exactly that reason (it now lives on the web home page only); the mobile app has no such table, but it too must use `examine-now`.

The patient API gets **no new fields**; its one visible effect is that an appointment examined out of turn becomes `status: "in_progress"` with `queue_number: null` and `expected_time: null` (same `id`) — see the patient delta document.

### Dialog copy (matches the web dashboard)

`X` is `details.target_patient.name`; `Y` is `details.current_patient.name`. These are suggestions — keep the web wording so both surfaces read the same.

| Moment | Title | Body | Confirm label |
|---|---|---|---|
| Before `POST …/pause` | إيقاف الاستقبال مؤقتاً؟ | لن يُقبل أي حجز جديد أثناء الإيقاف، وتُضاف مدة الإيقاف إلى تأخير المواعيد عند الاستئناف. | إيقاف |
| `SESSION_ACTIVATION_REQUIRED`, `required_action: "start"` | بدء الجلسة ومعاينة المريض؟ | ستبدأ الجلسة الآن، ثم تبدأ معاينة X. | بدء ومعاينة |
| `SESSION_ACTIVATION_REQUIRED`, `required_action: "resume"`, `current_patient: null` | استئناف الجلسة ومعاينة المريض؟ | ستُستأنف الجلسة، ثم تبدأ معاينة X. | استئناف ومعاينة |
| `SESSION_ACTIVATION_REQUIRED`, `required_action: "resume"`, `current_patient` present (merged dialog) | استئناف الجلسة ومعاينة المريض؟ | ستُستأنف الجلسة، وتنتهي معاينة Y، ثم تبدأ معاينة X. | استئناف ومعاينة |
| `CURRENT_PATIENT_EXISTS` | إنهاء المعاينة الحالية؟ | سينهي هذا استشارة Y ويبدأ استشارة X. | تأكيد |

The control's own label is «إيقاف الاستقبال مؤقتاً» while the session is `open` and «استئناف الاستقبال» while it is `paused`.

## 4. New or modified endpoints

**2026-10-06 (cancellation reason):** `POST /api/v1/staff/visits/{visit}/cancel` — `cancellation_reason` is now **optional** (was required). A relaxation only; see [`MOBILE_STAFF_CANCELLATION_REASON.md`](./MOBILE_STAFF_CANCELLATION_REASON.md).

**2026-09-22 audit:** none. No endpoint was added, removed, or changed as a result of that audit.

**v11 (2026-10-05):** no endpoint was added or removed, and no response field was added. One request field and one error code are new, and four existing endpoints behave differently:

| Method & path | Change |
|---|---|
| `POST /api/v1/staff/visits/{visit}/examine-now` (web: `POST /staff/api/visits/{visit}/examine-now`) | **Request:** new optional boolean `confirm_session_activation`, next to `confirm_end_current` (non-boolean ⇒ `422`). **New `409 SESSION_ACTIVATION_REQUIRED`** — a confirmation, not a refusal — with `errors.details { required_action: "start"\|"resume", planned_start_at, target_patient {visit_id, name}, current_patient {visit_id, name}\|null }`. **`422 VALIDATION_FAILED`** (`details.planned_start_at`) when the session has not reached its planned start — never relaxed by any flag. **`409 SESSION_NOT_ACTIVE`** (`details.current_status`, `details.attempted_action: "examine"`) for a `completed`/`cancelled` session, or a `paused` one that never started. `CURRENT_PATIENT_EXISTS` and `INVALID_STATUS_TRANSITION` are unchanged. Check order: visit eligibility → session state → current patient. **Behaviour:** with `confirm_session_activation` the same request starts (records `actual_started_at`, freezes the pre-start delay at its last 5-minute step) or resumes (resolves the open pause, adds the interruption once) the session **without auto-admitting anyone**, then examines the target; out of turn it **releases the target's place and number**. **Authorization:** `VisitPolicy::examineNow`, and with the flag also `SessionVisitPolicy::start` and `::resume` — all the same clinic-scope check today; another clinic's staff ⇒ `403` and nothing is started. |
| `GET /api/v1/staff/sessions/{sessionVisit}/visits` | **No new fields.** Released rows are listed **after everyone who has a position** with `internal_queue_number: null`; `queue_number` is also `null` for a released patient (in the room or `completed`); `expected_time` is `null` for the one in the room. `current_patient` unchanged. Waiting appointments' `expected_time` can now move **later** immediately after an out-of-turn examination. |
| `PATCH /api/v1/staff/visits/{visit}/status` | `status: "deferred"` for a patient whose place was released ⇒ `409 INVALID_STATUS_TRANSITION` with `errors.details.reason: "place_released"` (also `current_status`, `requested_status`). Not refused for a number-less patient who kept their place (an unnumbered insertion examined in turn). `no_show` and `completed` still work; completing the current patient still auto-advances to the lowest-key **waiting** appointment, so a released patient is never a candidate. |
| `POST /api/v1/staff/sessions/{sessionVisit}/start`, `…/pause`, `…/resume` | **Contract unchanged.** Start and Resume still auto-admit; `can_start` keeps its meaning. The web home page offered pause/resume from 2026-10-05 and no longer does (§3a, item 5), and "Examine now" with `confirm_session_activation` is the alternative that starts or resumes without admitting. |

## 5. New or modified SSE events

**2026-09-22 audit:** none. All four staff-facing event classes (`VisitChanged` → `visit.changed`, `SessionLifecycleChanged` → `session.lifecycle_changed`, `SessionQueueRecalculated` → `session.queue_recalculated`, `SessionDelayTicked` → `session.delay_ticked`) were already documented and already wired to both surfaces via the single canonical `GET /api/v1/staff/events?ticket=...` stream (there is deliberately no separate `/staff/api/events` mount — see `STAFF_SSE_DOCS.md` §11).

**v11 (2026-10-05):** no new event type and no new payload field, but what an `examine-now` publishes — after the commit, nothing at all if the request was refused — is richer than before (details in `STAFF_SSE_DOCS.md` §7.1–§7.3):

- **`visit.changed`** (`status_changed`) for the examined visit — with `queue_number: null` and `expected_time: null` when its place was released — and, when the request ended a current patient, a **second** `status_changed` (`completed`) for that patient. Apply both; do not read a `null` `queue_number` on an `in_progress`/`completed` visit as "not assigned yet".
- **`session.lifecycle_changed`** (`started` or `resumed`) can now come from `examine-now` as well as from the Start and Resume endpoints, **without any patient being auto-admitted**. Never infer who is in the room from this event; read the accompanying `visit.changed`.
- **`session.queue_recalculated`**: one event listing every appointment whose Expected Time moved, which after an out-of-turn examination can be **many visits**; the examined visit is excluded. The per-minute live-delay tick (`LIVE_DELAY_SSE_BROADCASTING.md`) keeps reporting the same movement through this event while the consultation overruns.
- **Typical order** of one request: `session.lifecycle_changed` (only if the session was activated), `visit.changed` (examined), `visit.changed` (ended patient, only if one was in the room), `session.queue_recalculated` (only if a time moved). Typical, not guaranteed — SSE is a hint to refresh, never the authority.

## 6. Breaking vs non-breaking

**2026-09-22 audit:** not applicable — no change was made.

**v11 (2026-10-05):**

*Non-breaking (additive):*

- The new optional request field `confirm_session_activation`. A client that never sends it still works — it simply receives `SESSION_ACTIVATION_REQUIRED` where the session is not running.
- The new error code `SESSION_ACTIVATION_REQUIRED`.
- No response field was added and no SSE event or payload changed shape.

*Behaviour changes that an older client may mishandle — these are the reason §3a is a checklist:*

- **A `null` `queue_number` and a `null` `internal_queue_number` on a patient who is `in_progress` or `completed`**, and a `null` `expected_time` on the one in the room. A client that parses `internal_queue_number` as a non-null integer, uses it as a sort key without a null guard, or shows "assigned when called" for any null number will crash, mis-order the list, or show a false message.
- **`examine-now` now looks at the session's state.** Before v11 it did not ask whether the session was running; now a session that has not started or is paused is answered with a confirmation (`409 SESSION_ACTIVATION_REQUIRED`), a session that has not reached its planned start with `422`, and a closed day with `409 SESSION_NOT_ACTIVE`.
- **A `409` that must open a dialog.** `SESSION_ACTIVATION_REQUIRED` is a confirmation, not a failure: a client that treats every unknown `409` as an error toast leaves the employee stuck.
- **The button must not be pre-disabled.** A client that greys out "Examine now" while `is_started` is `false` (or the session is paused) can never reach the new flow, and will also keep the button disabled in states the server would now accept.
- **`PATCH status=deferred` can now be refused** (`409`, `details.reason: "place_released"`) for the patient in the room who was examined out of turn. A client that offers "late / deferred" on the current-patient card should handle the refusal — or hide the action when `queue_number` and `internal_queue_number` are both `null`.
- **Expected Times can be pushed later at once** after an out-of-turn examination (never earlier). Nothing to build, but a client that caches a published time must replace it with the server's later one.

## 7. Auth/guard reminders

- Staff mobile endpoints use the `auth:staff` guard (Sanctum bearer tokens), distinct from the `auth:patient` guard; the two token types are never interchangeable and the SSE stream endpoint is deliberately outside `auth:staff` (ticket-authenticated instead — mint via `POST /api/v1/staff/events/ticket` first).
- No route is role-gated: `doctor` and `secretary` have identical API privileges. Do not build client-side role checks that assume otherwise.
- *(v11)* `confirm_session_activation: true` additionally requires the caller to be allowed to start **and** resume the session (`SessionVisitPolicy::start` and `::resume`). Both are the same clinic-scope check as examining today, identical for both roles; another clinic's staff get `403` and nothing is started.

## 8. Migration/config steps for backend deployers

**2026-09-22 audit:** none.

**v11 (2026-10-05) — one migration, no config:** `2026_10_05_000002_add_place_released_at_to_visits_table`. It adds the nullable `visits.place_released_at` datetime, a STORED generated column `visits.holds_place` (1 while the row occupies its internal key, otherwise `NULL`), and re-scopes the unique index `v_sv_sk_uq` to `(session_visit_id, sort_key, holds_place)` so the next occupant of a released place can share its key. `is_live` is unchanged and still guards one-booking-per-attendee.

- **Run the migration before the new code takes traffic.** The queue endpoints now read `visits.place_released_at`; new code against an unmigrated database fails every queue read with a 500 (`Unknown column 'place_released_at'`) until the migration has run — this happened for about 25 seconds on the development database while the code was ahead of the migration. Migrate first (or in the same release step), then switch traffic.
- **Deploy outside clinic hours.** The migration drops and re-creates a unique index and adds a stored generated column on `visits`, which can rebuild the table and block writes while it runs.
- **No data migration.** Existing appointments are untouched and nothing is released retroactively.
- **`down()` caveat.** Once a released place has a new occupant, two rows share one key, which the previous index would reject — roll back only while no place has been released, or after resolving those rows by hand.
- Deploy the backend **before** shipping the app build that implements §3a; the old app keeps working but meets the behaviour changes listed in §6.

## 9. Unchanged but required (pointer list)

- Full endpoint/response contract: `STAFF_API_DOCS.md`.
- Full SSE event/payload contract: `STAFF_SSE_DOCS.md`.
- Live pre-start delay tick mechanics and its one known cross-cutting limitation (§10 below): `LIVE_DELAY_SSE_BROADCASTING.md`.
- *(v11)* "Examine now", the `SESSION_ACTIVATION_REQUIRED` flow, intake controls and the out-of-turn rules: `STAFF_API_DOCS.md` §8.1a, §7.3 (rules 2–5, 8, 9 and the reference case), §7.4, §7.8, §8.1.
- *(v11)* The golden scenarios S1–S10 in §12 below — the shared parity test pack.
- *(v11)* The patient-app counterpart of the same change: [`MOBILE_PATIENT_API_SSE_CHANGES.md`](./MOBILE_PATIENT_API_SSE_CHANGES.md) (maintained separately).

## 10. Internal fixes with no API change

**2026-09-22 audit:** none found specific to the staff surface. One pre-existing, already-documented limitation was re-confirmed during this audit (not fixed — affects web and mobile identically, so it is out of scope for a parity pass): the per-minute pre-start delay tick job dispatches `SessionDelayTicked` without also dispatching `SessionQueueRecalculated`, so a connected client's per-visit `expected_time` does not live-update during the pre-start window (see `LIVE_DELAY_SSE_BROADCASTING.md` and the matching note in `MOBILE_PATIENT_API_SSE_CHANGES.md` §10). *(Superseded in part by Spec v9, 2026-10-05, §12.3a: the pre-start delay is now a start floor, not a flat input to every visit's `expected_time`, so this limitation affects only the few appointments the floor actually moves.)*

**v11 (2026-10-05):** `examine-now` moved out of `VisitStatusService` into its own `ExamineNowService`; the web removed its "Examine now" button from the appointments table (it called the generic status endpoint with `in_progress`, which has returned `422` since 2026-09-20) and keeps it on the home page only. Neither changes anything a mobile client calls beyond what §4 lists.

## 11. Not done / explicitly out of scope for this pass

- No new device-registration mirror was added to the web surface — intentionally, since a browser has nothing to register.
- The live pre-start delay/queue-recalculation gap in §10 was **not** fixed here; it is a pre-existing cross-surface issue, not a mobile parity gap, and fixing it would touch scheduling broadcast internals beyond this audit's scope.

## 12. Golden scenarios (v11, 2026-10-05) — the shared parity test pack

Web and mobile are tested against these. Expected values are verified by automated tests on the backend; a mobile build should reproduce them through its own UI/state layer. Unless a scenario says otherwise: the session is `open` and started on time at 09:00, the clock is 09:20, and `D` (the consultation duration) is 15 minutes.

**The reference queue** used by S2–S5, S9: p1 `completed` (ended 09:12), p2 `no_show` (a vacated place), p3 `booked` #3 (09:30), p4 `booked` #4 (09:45), p5 `booked` #5 (10:00), p6 **never booked** (an unclaimed position), p7 `booked` #7 (10:30), p8 `booked` #8 (10:45); room free. Internal keys are `n × 1000`.

| # | Scenario | Inputs | Exact expected outputs |
|---|---|---|---|
| S1 | **In turn** | p1 `completed`, p2 `no_show`, p3 `booked` #3. Press "Examine now" on p3 at 09:20, no flags | `200`. p3 `in_progress`; it **stays `queue_number` 3, `internal_queue_number` 3000**; its place is **not** released. No other number or key changes |
| S2 | **Out of turn** | The reference queue. Press "Examine now" on p5 (p3 and p4 wait ahead of it) | `200`. p5 `in_progress`, `queue_number: null`, `internal_queue_number: null`, `expected_time: null`, `started_at` set; it is `current_patient` and is listed after everyone who has a position. **p3 09:35 · p4 09:50 · p7 10:30 · p8 10:45.** p5's released place shows **10:05** for whoever books it. No other number or key changes |
| S3 | **Packed** | As S2, but p6 is booked | As S2, and the push is no longer absorbed: **p6 10:20 · p7 10:35 · p8 10:50** |
| S4 | **Reuse** | After S2, a staff booking with no time given | Created with **`queue_number` 5, `internal_queue_number` 5000, `expected_time` 10:05** (p2's vacated place is skipped: its cascaded time 09:15 has elapsed). The patient in the room stays number-less (`null`/`null`) |
| S5 | **Capacity** | After S2; then after S4; then S4 with `max_patients` = 7 | S2 leaves `booked_count` unchanged (**7**); S4 makes it **8**. With `max_patients` 7, the S4 booking answers `409 OVER_CAPACITY_CONFIRMATION_REQUIRED` — releasing a place frees no seat |
| S6 | **Not started** | Planned 09:00, now 09:20, session `open` and **not started**, p1 and p2 `booked`. Press p2, no flags; then resend with `confirm_session_activation: true` | First: `409 SESSION_ACTIVATION_REQUIRED`, `required_action: "start"`, `current_patient: null`. Then `200`: `actual_started_at` set, `accumulated_delay_seconds` **1200** (the session's `delay_minutes` reads 20), p1 **still `booked`** (nobody auto-admitted), p2 `in_progress` with `queue_number: null` (it went ahead of p1) |
| S7 | **Too early** | Planned 09:00, now **08:30**, session not started. Press a waiting appointment, with and without `confirm_session_activation` | `422 VALIDATION_FAILED`, `details.planned_start_at`, both times. Nothing changes: the session is not started and the appointment is still waiting |
| S8 | **Paused, patient in the room** | Session paused at 09:10 (it had been started), now 09:20. Patient C is `in_progress`; patient Y is `booked`. Press Y; then resend with **only** `confirm_session_activation`; then with **both** flags | First: `409 SESSION_ACTIVATION_REQUIRED`, `required_action: "resume"`, `current_patient` = C. Only the activation flag: `409 CURRENT_PATIENT_EXISTS`, and the session is **still `paused`**. Both flags: `200` — session `open`, `accumulated_delay_seconds` **+600** (`delay_minutes` +10), C `completed` with `ended_at`, Y `in_progress` |
| S9 | **No way back** | After S2: `PATCH …/visits/{p5}/status` with `deferred` | `409 INVALID_STATUS_TRANSITION`, `errors.details.reason: "place_released"` |
| S10 | **Closed day** | The session is `completed` or `cancelled`. Press any appointment, with every flag | `409 SESSION_NOT_ACTIVE`, `details.current_status`, `details.attempted_action: "examine"` |

# Mobile Staff API & SSE — Parity Change Log

**Status:** No code changes required · **Date:** 2026-09-22 · **Audience:** Flutter clinic-staff app developers

---

## 1. Purpose

This is a **delta document**, not a full contract. It records the outcome of the 2026-09-22 web/mobile parity audit for the Staff (clinic doctor/secretary) surface. The web Blade dashboard remains the product reference; this file exists so mobile developers don't have to diff route files to find out what changed.

For the full, unchanged contract, keep using:

- [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) — REST contract
- [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md) — real-time events
- [`LIVE_DELAY_SSE_BROADCASTING.md`](./LIVE_DELAY_SSE_BROADCASTING.md) — live delay tick mechanics
- [`API_staff_clinic_login_DOCS`](./API_staff_clinic_login_DOCS) — auth (login, refresh, logout)

## 2. Audit method

Staff web capabilities were enumerated from `backend/routes/web.php` (Blade pages) and `backend/routes/web/staff-api.php` (the session-authenticated JSON API those pages call), then matched one-for-one against the mobile surface in `backend/routes/api.php`, `backend/routes/api/v1.php`, `backend/routes/api/v1/staff.php`, and `backend/routes/api/v1/staff-events.php`. `backend/routes/web/staff-api.php` explicitly re-mounts the same `Api\V1\Staff\*` controllers the mobile routes use, rather than reimplementing anything — so this audit largely confirmed architecture already in place rather than finding drift.

## 3. Result: no gaps found

**The Staff mobile API is already a strict superset of the Staff web API.** Every capability available on the web dashboard — auth, `/me`, clinic settings view/edit, schedule template CRUD, sessions-by-date, session Start, pause/resume, cancel-day, postpone (single and group, same-day and different-day), add walk-in/manual visit with the over-capacity warn-and-confirm flow, examine-now, visit status transitions (`deferred`/`completed`/`no_show`/cancelled), visit cancel, patient search/detail, notifications history, and SSE ticket-mint + stream — is present under `/api/v1/staff/*` using the identical controller, Service, Form Request, and Policy as the web route. No route, field, or authorization rule needed to be added, and nothing below required a code change.

The one asymmetry found (`POST /api/v1/staff/device-tokens`, FCM push-token registration) has **no web counterpart**, but that is correct: a browser tab has no device token to register, so this is mobile-only by design, not a missing web feature and not a parity gap in mobile's favor requiring any action.

Role (`doctor` vs `secretary`) is confirmed display-only everywhere — every Policy checked (`SessionVisitPolicy`, `ClinicPolicy`, `ScheduleTemplatePolicy`, `VisitPolicy`, `ClinicPatientPolicy`) authorizes on clinic scope only, identically for both roles, on both surfaces.

## 4. New or modified endpoints

None. No endpoint was added, removed, or changed as a result of this audit.

## 5. New or modified SSE events

None. All four staff-facing event classes (`VisitChanged` → `visit.changed`, `SessionLifecycleChanged` → `session.lifecycle_changed`, `SessionQueueRecalculated` → `session.queue_recalculated`, `SessionDelayTicked` → `session.delay_ticked`) were already documented and already wired to both surfaces via the single canonical `GET /api/v1/staff/events?ticket=...` stream (there is deliberately no separate `/staff/api/events` mount — see `STAFF_SSE_DOCS.md` §11).

## 6. Breaking vs non-breaking

Not applicable — no change was made.

## 7. Auth/guard reminders

- Staff mobile endpoints use the `auth:staff` guard (Sanctum bearer tokens), distinct from the `auth:patient` guard; the two token types are never interchangeable and the SSE stream endpoint is deliberately outside `auth:staff` (ticket-authenticated instead — mint via `POST /api/v1/staff/events/ticket` first).
- No route is role-gated: `doctor` and `secretary` have identical API privileges. Do not build client-side role checks that assume otherwise.

## 8. Migration/config steps for backend deployers

None.

## 9. Unchanged but required (pointer list)

- Full endpoint/response contract: `STAFF_API_DOCS.md`.
- Full SSE event/payload contract: `STAFF_SSE_DOCS.md`.
- Live pre-start delay tick mechanics and its one known cross-cutting limitation (§10 below): `LIVE_DELAY_SSE_BROADCASTING.md`.

## 10. Internal fixes with no API change

None found specific to the staff surface. One pre-existing, already-documented limitation was re-confirmed during this audit (not fixed — affects web and mobile identically, so it is out of scope for a parity pass): the per-minute pre-start delay tick job dispatches `SessionDelayTicked` without also dispatching `SessionQueueRecalculated`, so a connected client's per-visit `expected_time` does not live-update during the pre-start window (see `LIVE_DELAY_SSE_BROADCASTING.md` and the matching note in `MOBILE_PATIENT_API_SSE_CHANGES.md` §10).

## 11. Not done / explicitly out of scope for this pass

- No new device-registration mirror was added to the web surface — intentionally, since a browser has nothing to register.
- The live pre-start delay/queue-recalculation gap in §10 was **not** fixed here; it is a pre-existing cross-surface issue, not a mobile parity gap, and fixing it would touch scheduling broadcast internals beyond this audit's scope.

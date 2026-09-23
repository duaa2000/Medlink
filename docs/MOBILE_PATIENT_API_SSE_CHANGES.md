# Mobile Patient API & SSE — Parity Change Log

**Status:** Applied · **Date:** 2026-09-23 · **Audience:** Flutter patient app developers

---

## 1. Purpose

This is a **delta document**, not a full contract. It lists only what changed or was added to the Patient mobile API/SSE surface during the 2026-09-22 web/mobile parity audit. The web Blade app remains the product reference for what MedLink can do; this file exists so mobile developers don't have to diff route files to find out what's new.

For the full, unchanged contract, keep using:

- [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) — REST contract
- [`PATIENT_SSE_DOCS.md`](./PATIENT_SSE_DOCS.md) — real-time events
- [`API_patient _login_Documentation.md`](./API_patient%20_login_Documentation.md) — auth (OTP, refresh, logout)

## 2. Audit method

Patient web capabilities were enumerated from `backend/routes/web.php` and `backend/routes/web/patient-api.php` (Blade pages + the session-authenticated JSON API those pages call), then matched one-for-one against the mobile surface in `backend/routes/api.php`, `backend/routes/api/v1.php`, `backend/routes/api/v1/patient.php`, and `backend/routes/api/v1/patient-events.php`. Web and mobile already share the same controllers/services for almost everything (`Api\V1\Patient\*`, `Api\V1\Public\DiscoveryController`) — the web route file re-mounts them behind the session guard rather than reimplementing anything. Because of that shared-controller architecture, the gap surface turned out to be exactly one missing route.

## 3. New or modified endpoints

| Method & path | Auth | Purpose | Request/response highlights | Change |
|---|---|---|---|---|
| `GET /api/v1/patient/notifications` | `Authorization: Bearer <access_token>` (patient guard + verified phone) | The patient's own notification history (what the FCM dispatcher has recorded — bookings, reminders, cancellations, queue updates, emergency notices). Previously only reachable from the Blade UI at `patient/api/notifications`; mobile had **no route to this controller at all**. | Query params: `page`, `per_page` (default 20). Standard paginated envelope: `data.items[]` of `{id, purpose, label, status, visit_id, sent_at, requested_at}` plus `data.pagination`. `label` is Arabic presentation copy derived from `purpose` (no raw title/body text is ever persisted — see `NOTIFICATION_SYSTEM_PLAN.md` §5.1). Scoped strictly to the caller's own `patient_id`; 401 if unauthenticated. | **Added** (route only — the controller, `App\Http\Controllers\Api\V1\Patient\NotificationController::index`, and its resource already existed and were already covered by tests via the web route) |
| `GET /api/v1/patient/visits` and `GET /api/v1/patient/visits/{visit}` | `Authorization: Bearer <access_token>` (patient guard + verified phone) | Patient appointment responses now include the additive `session_state` object: one `doctor_started` boolean, server-derived `delay_minutes` in five-minute steps, and localized `message`. | No request changes. Existing response fields are unchanged. The same field is returned to the web client because both surfaces share `VisitResource`. Existing Flutter clients can safely ignore it immediately; to show the same status as web, consume the single `doctor_started` boolean and its `message`, not two separate booleans or client-composed state. | **Added field** |

No other endpoint's request shape, response shape, status codes, or auth requirement changed.

## 4. New or modified SSE events

No SSE payload changed. The patient SSE contract (`visit.changed`, `session.queue_recalculated`, ticket-mint at `POST /api/v1/patient/events/ticket`, stream at `GET /api/v1/patient/events`) remains a notification-and-refresh contract; clients fetch the additive `session_state` field from the shared REST resource.

## 5. Breaking vs non-breaking

**Non-breaking, additive only.** Existing mobile clients continue to work unmodified because unknown response fields are safely ignored. No request, status code, or event changed. Mobile should consume the single `session_state.doctor_started` boolean and its server-supplied `message` when adopting the new status display; it should not model two separate start booleans.

## 6. Auth/guard reminders

- Patient mobile endpoints use the `auth:patient` guard (Sanctum bearer tokens) plus the `patient.verified` middleware (phone must be verified) — same as every other `/api/v1/patient/*` route. There is nothing guard-specific about the new endpoint.
- Patient and staff tokens are never interchangeable; this endpoint only ever returns rows scoped by `patient_id`.

## 7. Migration/config steps for backend deployers

None. This is a route registration only — no migration, no config, no queue/cache changes. A standard deploy (`route:cache` refresh if the deploy pipeline caches routes) is sufficient.

## 8. Unchanged but required (pointer list)

- Booking creation/cancellation, profile view/edit, availability lookup, discovery, and SSE ticket/stream all already had full mobile parity before this pass — no action needed, see `PATIENT_API_DOCS.md` / `PATIENT_SSE_DOCS.md`.
- `POST /api/v1/patient/device-tokens` (FCM registration) is mobile-only by design (the web Blade client has no device to register) — not a gap, not changed here.

## 9. Internal fixes with no API change

None for the patient surface in this pass.

## 10. Known pre-existing limitation (not fixed in this pass — out of scope)

`docs/LIVE_DELAY_SSE_BROADCASTING.md` already documents that the per-minute pre-start delay tick (`sessions:broadcast-live-delay-ticks`) dispatches `SessionDelayTicked` but does not also dispatch `SessionQueueRecalculated`, even though pre-start delay now feeds each visit's own `expected_time` (Spec §12.3a, Decision A). A connected client — mobile or web, identically — won't see `expected_time` live-tick during the pre-start window; it is only current on next fetch (visit list/detail, or a `visit.changed` triggered by another event). This affects both surfaces equally, so it is **not** a mobile/web parity gap and was left untouched per the parity-only scope of this audit. Flagging it here for visibility since it directly affects what a patient client displays during the pre-start window.

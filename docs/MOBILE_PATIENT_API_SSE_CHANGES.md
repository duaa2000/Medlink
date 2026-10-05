# Mobile Patient API & SSE — Parity Change Log

**Status:** Applied — the 2026-09-22 parity pass, plus the **v11 behaviour change of 2026-10-05 (§11)** · **Date:** 2026-10-05 (first issued 2026-09-23) · **Audience:** Flutter patient app developers

---

> **Updating the app for v11 (2026-10-05)? Read §11 first.** A patient the clinic examines out of turn now reads `status: "in_progress"` with `queue_number: null` and `expected_time: null`. No endpoint, field, status value, error code or event type was added — but a client that shows *"Queue number will be assigned when you are called."* for **any** `null` number will now tell a patient who is already in the consulting room that a number is on its way. §5 states the exact rule by `status`; §11 has the checklist and the scenarios.

## 1. Purpose

This is a **delta document**, not a full contract. It lists only what changed or was added to the Patient mobile API/SSE surface during the 2026-09-22 web/mobile parity audit, and (§11) the Scheduling Spec v11 behaviour change of 2026-10-05. The web Blade app remains the product reference for what MedLink can do; this file exists so mobile developers don't have to diff route files to find out what's new.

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
| `GET /api/v1/patient/visits` and `GET /api/v1/patient/visits/{visit}` *(v11, 2026-10-05)* | `Authorization: Bearer <access_token>` (patient guard + verified phone) | A patient the clinic **examines out of turn** is returned as the **same appointment** (same `id`) with `status: "in_progress"`, `queue_number: null` and `expected_time: null`; once finished it is `completed` with both still `null`. | No request change, no new field, no new error code. The `status` values and the `deferred` → `late` remap are unchanged. The exact rendering rule by `status` is in §5 and §11.2. | **Behaviour change** (not a shape change) |

No other endpoint's request shape, response shape, status codes, or auth requirement changed in the 2026-09-22 pass.

**v11 (2026-10-05): no new endpoint, field or error code — one behavioural change on the two visit reads above.** The new row above is the whole change: an appointment examined out of turn comes back with `in_progress` / `queue_number: null` / `expected_time: null`. Staff trigger it through `POST /api/v1/staff/visits/{visit}/examine-now` (a staff endpoint — see `STAFF_API_DOCS.md`); patients have no new call to make. Both clients read the same shared `VisitResource`. Details in §11.

## 4. New or modified SSE events

No SSE payload changed in the 2026-09-22 pass. The patient SSE contract (`visit.changed`, `session.queue_recalculated`, ticket-mint at `POST /api/v1/patient/events/ticket`, stream at `GET /api/v1/patient/events`) remains a notification-and-refresh contract; clients fetch the additive `session_state` field from the shared REST resource.

**v11 (2026-10-05) — still no new event type and no new field, but new values to handle:**

- **`visit.changed` · `status_changed` · `status: "in_progress"` may carry `queue_number: null` and `expected_time: null`** — the patient was examined out of turn. It is the **same `visit_id`**; there is no replacement appointment and no `booked` event for it (unlike a postponement, which arrives as `postponed` for the old `visit_id` followed by `booked` for a new one). `null` there is **not** "not yet assigned". Its later `completed` event also has both `null`. (`PATIENT_SSE_DOCS.md` §7.1)
- **`session.queue_recalculated`** — patients whose slot overlaps the out-of-turn consultation receive an entry for their own visit with a **later** `expected_time` (never earlier). The examined patient is not in `changes`; a patient behind an empty position receives nothing. (`PATIENT_SSE_DOCS.md` §7.2)
- **No push notification** is sent for the later time — do not wait for one. Update on the event, or re-fetch `GET /api/v1/patient/visits/{visit}`.

## 5. Breaking vs non-breaking

**2026-09-22 pass: non-breaking, additive only.** Existing mobile clients continue to work unmodified because unknown response fields are safely ignored. No request, status code, or event changed. Mobile should consume the single `session_state.doctor_started` boolean and its server-supplied `message` when adopting the new status display; it should not model two separate start booleans.

**v11 (2026-10-05): non-breaking on the wire, but not safe to ignore.** No request, status code, field or event type changed, so an unmodified client keeps parsing every response. It will, however, **mis-render** if it assumes either that *an active appointment always has a number* (an `in_progress` appointment can now have `queue_number: null`) or that *any `null` `queue_number` means the number will be assigned when the patient is called*. The exact rule, by `status` (full table in §11.2):

- `booked` or `late` (and the legacy `called`) with `queue_number: null` → **"Queue number will be assigned when you are called."** This is the only case in which a number is still to come.
- `in_progress` → **"you are now with the doctor"**. If `queue_number` / `expected_time` are `null` (examined out of turn), show no number and "—" for the time; if they are present (the patient was simply next in line), show them as before. **Never** the "assigned when you are called" copy.
- `completed`, `cancelled`, `no_show` → the finished / cancelled / no-show state only: no waiting copy and no number "still to come".

## 6. Auth/guard reminders

- Patient mobile endpoints use the `auth:patient` guard (Sanctum bearer tokens) plus the `patient.verified` middleware (phone must be verified) — same as every other `/api/v1/patient/*` route. There is nothing guard-specific about the new endpoint.
- Patient and staff tokens are never interchangeable; this endpoint only ever returns rows scoped by `patient_id`.

## 7. Migration/config steps for backend deployers

**For the 2026-09-22 pass: none.** It was a route registration only — no migration, no config, no queue/cache changes. A standard deploy (`route:cache` refresh if the deploy pipeline caches routes) was sufficient.

**For v11 (2026-10-05): one migration** — `2026_10_05_000002_add_place_released_at_to_visits_table`. Run it with the v11 deploy; details and the rollback caveat are in §11.6.

## 8. Unchanged but required (pointer list)

- Booking creation/cancellation, profile view/edit, availability lookup, discovery, and SSE ticket/stream all already had full mobile parity before this pass — no action needed, see `PATIENT_API_DOCS.md` / `PATIENT_SSE_DOCS.md`.
- `POST /api/v1/patient/device-tokens` (FCM registration) is mobile-only by design (the web Blade client has no device to register) — not a gap, not changed here.
- For the v11 behaviour change, see §11. `GET /api/v1/patient/visits/{visit}` remains the source of truth to reconcile against after any `visit.changed` or `session.queue_recalculated` event.

## 9. Internal fixes with no API change

None for the patient surface in the 2026-09-22 pass.

**2026-10-05 — documentation corrections only, no API change.** Two stale statements were fixed so the Patient docs agree with the implementation: `PATIENT_API_DOCS.md` §11 said a same-day postponement leaves `queue_number` unchanged (a postponed patient **always** receives a new number, Spec v6.2/v8), and the `PATIENT_SSE_DOCS.md` change log said a postponement to another day arrives as `cancelled` then `booked` (both same-day and different-day moves arrive as `postponed` then `booked`). Nothing in the code or the wire format changed for either.

## 10. Known pre-existing limitation (not fixed in this pass — out of scope)

`docs/LIVE_DELAY_SSE_BROADCASTING.md` already documents that the per-minute pre-start delay tick (`sessions:broadcast-live-delay-ticks`) dispatches `SessionDelayTicked` but does not also dispatch `SessionQueueRecalculated`, even though pre-start delay now feeds each visit's own `expected_time` (Spec §12.3a, Decision A). A connected client — mobile or web, identically — won't see `expected_time` live-tick during the pre-start window; it is only current on next fetch (visit list/detail, or a `visit.changed` triggered by another event). This affects both surfaces equally, so it is **not** a mobile/web parity gap and was left untouched per the parity-only scope of this audit. Flagging it here for visibility since it directly affects what a patient client displays during the pre-start window. *(Superseded in part by Spec v9, 2026-10-05, §12.3a: the pre-start delay is now a start floor, not a flat input to every visit's `expected_time`, so this limitation affects only the few appointments the floor actually moves.)*

## 11. v11 (2026-10-05) — A patient examined out of turn

**Scope:** Scheduling Spec v11 (§10, §12.2a). **No new endpoint, no new field, no new status value, no new error code, no new event type** on the patient surface — one behaviour change that the patient screens must render correctly. The Blade patient app already behaves as described here; mobile and web must show the same thing, and every rule below is decided by the server.

### 11.1 What changed

When clinic staff press **Examine now** on a waiting appointment (`POST /api/v1/staff/visits/{visit}/examine-now` — a staff endpoint, `STAFF_API_DOCS.md`) and at least one other appointment that is still waiting sits **ahead** of it in the queue's internal order, that patient goes into the room ahead of them and **gives up their place and number**. It is the **same appointment** — same `id`, same history, same SSE stream, no replacement appointment — and from then on it reads:

- `status: "in_progress"` (later `completed`);
- `queue_number: null` — for the rest of its life, also once `completed`;
- `expected_time: null`.

If nobody waiting sits ahead of the patient (they are simply next, including a late patient who is first in line), nothing changes for them: they keep their number and place and show them exactly as before.

Two side effects a patient can notice:

- Patients whose slot overlaps the out-of-turn consultation are pushed **later** — never earlier (§11.4).
- The place the patient left can be taken by the clinic's next booking, and **its number goes to that new appointment** (a different `id`) — scenario S4.

Releasing a place does **not** free a seat: the appointment still counts toward `booked_count` and capacity (`PATIENT_API_DOCS.md` §7.4), exactly as an ordinary consultation does.

### 11.2 The exact rendering rule — by `status`

| `status` | `queue_number` | `expected_time` | Render |
|---|---|---|---|
| `booked`, `late` (and the legacy `called`) | a number, or `null` for an unnumbered staff insertion | a time | the number if present; if `null`: **"Queue number will be assigned when you are called."** — the only case that shows this copy |
| `in_progress` | a number (in turn) or `null` (examined out of turn) | a time, or `null` | **"You are now with the doctor"** (`أنت الآن مع الطبيب`); the number only if present; "—" for a `null` time; **never** the "assigned when you are called" copy |
| `completed` | the number it had; `null` if it was examined out of turn | `null` | the finished state; no waiting copy |
| `cancelled`, `no_show` | `null` (Spec v8) | `null` | the cancelled / no-show state; no number, no waiting copy |

### 11.3 Patient-screen checklist

- [ ] `booked` / `late` with `queue_number: null` → "Queue number will be assigned when you are called."
- [ ] `in_progress` → "you are now with the doctor"; no number when `queue_number` is `null`; "—" for a `null` `expected_time`.
- [ ] `completed` / `cancelled` / `no_show` → no waiting copy and no number "still to come" (the web queue screen also stops refreshing a finished appointment).
- [ ] Never show "assigned when you are called" for a `null` number on any status other than `booked` / `late`.
- [ ] Never derive state from the list index, from "how many are ahead", or from the presence of a number — `status` decides. No placeholder, provisional or computed number, ever.
- [ ] Apply a `null` literally: if a refresh or an event reports `queue_number: null` for an appointment that previously showed a number, remove the number.
- [ ] Keep tracking the **same `visit_id`**: this transition creates no new appointment (a postponement does: `postponed` for the old `visit_id`, then `booked` for a new one).
- [ ] Key local state by `visit_id`, never by `queue_number` — number 5 can end up on a different appointment (S4).
- [ ] Treat `expected_time: null` as "—": not an error and not a reason to retry.
- [ ] Expect later times, never earlier ones; never show or announce an earlier time.
- [ ] Do not wait for a push notification for a later time; update on `session.queue_recalculated` or on the next fetch.
- [ ] Mirror the web screens (`backend/public/js/patient/confirmed.js`, `backend/public/js/patient/queue.js`), which already implement this rule.

### 11.4 Realtime (see §4)

- **The examined patient:** `visit.changed` · `status_changed` · `status: "in_progress"` · `queue_number: null` · `expected_time: null`. They are excluded from the `session.queue_recalculated` triggered by their own examination; their change arrives only as that `visit.changed`.
- **Patients pushed later:** `session.queue_recalculated` with an entry for their own visit and a later `expected_time`. A patient the push does not reach (an unclaimed position absorbs it) receives nothing.
- **A consultation that overruns:** while the out-of-turn consultation outlasts its assumed duration, the times behind it keep moving with the clock; the existing per-minute sweep (`PATIENT_SSE_DOCS.md` §2) delivers those as the same `session.queue_recalculated`.
- **Nothing else:** no new event type and no push notification. Events are hints (`PATIENT_SSE_DOCS.md` §8) — re-fetch `GET /api/v1/patient/visits/{visit}` when in doubt.

### 11.5 Golden scenarios, as the patient sees them

These are the patient-side halves of scenarios shared by web and mobile; their expected values are asserted by automated tests (`backend/tests/Feature/Visits/ExamineNowOutOfTurnTest.php`, `ReleasedPlaceTest.php`, `backend/tests/Unit/Services/Scheduling/RoomBusyFloorTest.php`). The **full scenario pack S1–S10** — including the staff dialogs for starting or resuming a session, which patients never see — is in [`MOBILE_STAFF_API_SSE_CHANGES.md`](./MOBILE_STAFF_API_SSE_CHANGES.md); use it as the shared test script rather than a second copy here.

**Setup (S2, S3, S4).** Consultation duration `D` = 15 min; planned start 09:00, started on time; the clock reads 09:20. Queue: p1 `completed` (ended 09:12) · p2 `no_show` (a vacated place) · p3 `booked` #3 at 09:30 · p4 `booked` #4 at 09:45 · p5 `booked` #5 at 10:00 · p6 never booked (an unclaimed position) · p7 `booked` #7 at 10:30 · p8 `booked` #8 at 10:45. Staff press **Examine now** on p5; p3 and p4 are waiting ahead of it, so p5 goes in **out of turn**.

**S2 — Out of turn.**

| Patient | Events on their own stream | Afterwards (`GET /api/v1/patient/visits/{id}`) |
|---|---|---|
| p5 — examined | `visit.changed` · `status_changed` · `status: "in_progress"` · `queue_number: null` · `expected_time: null` (same `visit_id`; no `booked` event, no new appointment) | `in_progress` · `queue_number: null` · `expected_time: null` |
| p3 | `session.queue_recalculated` — an entry for p3 with `expected_time` 09:35; no `visit.changed` | `booked` · #3 · 09:35 (was 09:30) |
| p4 | `session.queue_recalculated` — an entry for p4 with `expected_time` 09:50 | `booked` · #4 · 09:50 (was 09:45) |
| p7, p8 | nothing — the unclaimed position p6 absorbs the push | unchanged: #7 at 10:30, #8 at 10:45 |
| p1, p2 | nothing | p1 `completed`; p2 `no_show` with `queue_number: null` |

**S3 — Packed (S2, but p6 had booked, so nothing absorbs the push).** p5, p3 and p4 as in S2; and now **p6 → 10:20** (was 10:15), **p7 → 10:35**, **p8 → 10:50**, each receiving one `session.queue_recalculated` entry for their own visit. The lateness runs on through the released place, which keeps reserving one consultation until someone takes it — the conservative price of never moving a time earlier.

**S4 — The place is reused.** After S2 (the clock still reads 09:20), the clinic books a new patient (p9) with no requested time. p9's appointment is created with **`queue_number: 5`** and **`expected_time` 10:05** (p2's vacated place is skipped: its time, 09:15, has already passed), and p9 receives `visit.changed` · `booked` for it. p5 stays `in_progress` with `queue_number: null` — the number 5 is now on a *different* appointment. Nobody else is renumbered and no one else's time moves.

For contrast, **S1 — In turn:** p3 pressed at 09:20 with p1 `completed` and p2 `no_show` ahead of it → p3 becomes `in_progress` and **keeps** `queue_number: 3`; nothing changes for anyone else. A client must not assume that `in_progress` means "no number".

### 11.6 For backend deployers

One migration: **`2026_10_05_000002_add_place_released_at_to_visits_table`**. Run `php artisan migrate` with the v11 deploy — the code reads the new column, so ship the migration and the code together. It adds the nullable `visits.place_released_at` datetime and a stored generated column `visits.holds_place`, and re-scopes the unique index `v_sv_sk_uq` from `(session_visit_id, sort_key, is_live)` to `(session_visit_id, sort_key, holds_place)`, so the next occupant of a released place can share its internal key. **No data is backfilled:** every existing appointment keeps `place_released_at = NULL`, so nothing changes for appointments that already exist. No config, queue or cache changes. **Rollback caveat:** `down()` cannot always run — once a released place has a new occupant, two rows share one key, which the old index rejects. Roll back only while no place has been released, or after resolving those rows by hand.

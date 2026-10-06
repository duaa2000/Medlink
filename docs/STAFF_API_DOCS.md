# MedLink — Clinic Staff API Documentation

**Status:** Draft contract for review · **Version:** v1 · **Audience:** Flutter mobile developers and Blade/JS web developers

---

## 1. Purpose and Scope

This document is the complete API contract for **clinic staff** endpoints: clinic configuration, weekly schedule management, session operation, the daily patient queue, appointment status management, and the clinic's patient roster. Patient-facing endpoints are documented separately in [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md).

The same endpoints serve the Flutter staff application and the Blade staff dashboard.

Two staff roles exist — `doctor` and `secretary`. **They currently have identical API privileges.** Authorization is scoped by clinic, not by role: a staff member can act only on their own clinic.

> **The server is the sole authority** for capacity, booking classification, and queue ordering. Clients display server results. A client must never compute queue order, capacity, or expected time locally.

### Related documents

| Document | Covers |
|---|---|
| [`API_staff_clinic_login_DOCS`](./API_staff_clinic_login_DOCS) | Staff authentication (login, refresh, logout) — still authoritative |
| [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) | Patient and public endpoints |
| [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md) | Real-time updates (SSE) for the clinic's queue |
| [`ARCHITECTURE.md`](./ARCHITECTURE.md) | System architecture |
| `MedLink_Booking_Policy.docx` | Domain rules referenced throughout as "Policy §n" |

---

## 2. Base URL, Headers, and Envelope

Base path for everything in this document: **`/api/v1/staff`**.

The pre-existing authentication endpoints (`/api/staff/auth/login`, `/api/auth/refresh`, `/api/auth/logout`, `/api/staff/me`) keep their original flat payloads permanently. Everything under `/api/v1` uses the envelope below.

```
Authorization: Bearer <staff access_token>
Accept: application/json
Content-Type: application/json      (writes only)
Idempotency-Key: <client-generated key>   (booking creation only)
```

**Idempotency.** Booking creation requires a client-supplied `Idempotency-Key`, scoped to endpoint + clinic + authenticated actor. Replaying the same key with the **same payload** returns the original booking rather than creating a duplicate. Replaying the same key with a **different payload** returns `409 Conflict` and does not modify the original booking. Keys are retained 24 hours, sufficient to cover retries; a failed request before booking creation may be retried with the same key (Scheduling Spec §17).

**There is no booking cutoff.** A five-minute pre-boundary cutoff was considered and deliberately dropped (Scheduling Spec §16). Bookings are gated by the daily-window state and by capacity, never by proximity to a boundary.

### Envelope

Every `/api/v1` response has **exactly four top-level keys**, always present.

```json
{ "success": true, "message": "optional string or null", "data": {}, "errors": null }
```

```json
{
  "success": false,
  "message": "human-readable summary",
  "data": null,
  "errors": { "code": "SESSION_NOT_ACTIVE", "details": { "current_status": "completed" } }
}
```

Branch on `errors.code`, never on `message` — it is localized and may change.

### Error codes

| `errors.code` | HTTP | Meaning |
|---|---|---|
| `VALIDATION_FAILED` | 422 | Validation failed. `details` is keyed by field name |
| `UNAUTHENTICATED` | 401 | Missing, expired, invalid, or revoked token |
| `FORBIDDEN` | 403 | Authenticated, but the resource is not in your clinic |
| `NOT_FOUND` | 404 | Does not exist or is not visible to you |
| `CONFLICT` | 409 | Conflicts with current state |
| `SESSION_NOT_ACTIVE` | 409 | Session state does not permit this action |
| `SESSION_ACTIVATION_REQUIRED` | 409 | *(New — v11, 2026-10-05.)* "Examine now" was requested while the session is not running — not started, or paused after having started. A **confirmation, not a refusal**: `details.required_action` says whether confirming will `start` or `resume` the session, and the same request with `confirm_session_activation: true` does that and then examines the patient (§8.1a) |
| `CURRENT_PATIENT_EXISTS` | 409 | *(Listed here from v11; the code is older.)* "Examine now" was requested while another appointment is `in_progress`. A confirmation, not a refusal: the same request with `confirm_end_current: true` completes that consultation first (§8.1a) |
| `INVALID_STATUS_TRANSITION` | 409 | Appointment cannot move to that status. `details.reason` is `"place_released"` when `deferred` is requested for a patient who was examined out of turn (§8.1) |
| `CANCELLATION_NOT_ALLOWED` | 409 | Appointment cannot be cancelled in its current state |
| `OVER_CAPACITY_CONFIRMATION_REQUIRED` | 409 | Booking would exceed the session capacity and was not confirmed (§7.9) |
| `POSTPONE_CONFIRMATION_REQUIRED` | 409 | Postponement was described but not confirmed (§7.7) |
| `POSTPONE_WOULD_MOVE_EARLIER` | 409 | Postponement target is earlier than an already-published `expected_time` (§7.7) |
| `VISIT_ALREADY_FINISHED` | 409 | Appointment is `completed` or `no_show` and cannot be postponed (§7.7) |
| `IDENTITY_RELINK_CONFIRMATION_REQUIRED` | 409 | A phone correction matches a different existing patient and `confirm_relink` was not sent (§8.3) |
| `IDENTITY_RELINK_TARGET_ALREADY_BOOKED` | 409 | The patient a correction would relink to already holds another active appointment in this session (§8.3) |
| `IDENTITY_CORRECTION_NOT_ALLOWED` | 409 | The visit is finished/in-progress, or its session has closed out — a correction no longer applies (§8.3) |
| `RATE_LIMITED` | 429 | Throttled. Honour `Retry-After` |
| `SCHEDULING_RULE_NOT_SPECIFIED` | 501 | Reserved for the few rules still marked UNRESOLVED in the Scheduling Algorithm specification (§11). No longer a blanket block |
| `SERVER_ERROR` | 500 | Unexpected failure. Never contains internal detail |

**Keys are never omitted.** A field with no value is `null`.

---

## 3. Authentication and Authorization

Authentication is unchanged — see [`API_staff_clinic_login_DOCS`](./API_staff_clinic_login_DOCS) for login, refresh, and logout.

**Guard scoping.** Staff and patient tokens are **not interchangeable**. A staff token is rejected with `401` on any `/api/v1/patient/**` route, and a patient token is rejected on every route in this document. Previously both were accepted on some routes; they are not any more.

**Clinic scoping.** A staff member belongs to exactly one clinic. Every resource in this document is filtered to that clinic on the server. Requesting a session, appointment, patient record, or clinic belonging to another clinic returns `403` or `404` — never data. **Do not send `clinic_id` in any request body**; it is derived from your token and is rejected with `422` if supplied.

**Role.** `doctor` and `secretary` have identical privileges on every endpoint in this document. The `role` field is returned for display purposes only.

**Refresh handling** belongs to the shared API client: on `401`, call `POST /api/auth/refresh` once, replace both tokens, retry once. On refresh failure, clear tokens and return to Login.

### Rate limits

| Scope | Limit |
|---|---|
| Reads | 120 requests/minute per staff member |
| Writes | 20 requests/minute per staff member |

---

## 4. Staff Profile

```
GET /api/v1/staff/me
```

Validates the session and returns the authenticated staff member with their clinic context. Call at app start and after a token refresh.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "id": 22,
    "full_name": "ميساء ناصر",
    "phone": "+963933445566",
    "role": "secretary",
    "status": "active",
    "clinic": { "clinic_id": 45, "address_text": "المزة، شارع الجلاء، بناء 12، طابق 3",
                "timezone": "Asia/Damascus" },
    "doctor": { "id": 12, "full_name": "د. ليلى حداد" }
  }
}
```

`clinic.clinic_id` is the id to use in the settings endpoints in §5.

---

## 5. Clinic Configuration

> **This is the only place the full booking configuration is exposed.** The public doctor profile endpoint deliberately withholds every field in this section — see [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) §6.4.

### 5.1 View full configuration

```
GET /api/v1/staff/clinics/{clinic}/settings
```

**Access:** any active staff member of that clinic, either role.

`{clinic}` **must be your own clinic id** (from §4). Any other id returns `403`, even if it exists. The path segment is descriptive; the server derives authority from your token, never from the URL.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "clinic_id": 45,
    "doctor": { "id": 12, "full_name": "د. ليلى حداد" },
    "governorate": { "id": 1, "code": "Damascus", "name_ar": "دمشق" },
    "address_text": "المزة، شارع الجلاء، بناء 12، طابق 3",
    "latitude": "33.510414",
    "longitude": "36.278336",
    "contact_phone": "+963112345678",
    "show_phone_to_patients": true,
    "timezone": "Asia/Damascus",
    "examination_fee": "50000.00",
    "patient_notes": "يرجى الحضور قبل الموعد بعشر دقائق وإحضار التقارير السابقة.",
    "standard_appointment_duration_minutes": 15,
    "advance_booking_window_days": 7,
    "daily_booking_enabled": true,
    "daily_booking_opens_minutes_before": 90,
    "daily_booking_opens_at": "08:00",
    "daily_booking_opens_days_before": 0,
    "daily_booking_closes_minutes_before": 30,
    "allow_patient_time_selection": false,
    "status": "active"
  }
}
```

#### What these settings mean

| Field | Effect |
|---|---|
| `show_phone_to_patients` | When `false`, patients see `phone_number: null` on the public doctor profile. Staff always see the real value here |
| `standard_appointment_duration_minutes` | The clinic's configured **average consultation duration**. This is the basis for Expected Time (Scheduling Spec §12.1) |
| `advance_booking_window_days` | How many *bookable* days ahead patients may book. Full days are skipped and do not count toward this number (Policy §7). Capped at 180 |
| `daily_booking_enabled` | When `false`, the whole session capacity is treated as advance booking; there is no daily split (Policy §5) |
| `daily_booking_opens_minutes_before` | **One of two ways the clinic employee states when the daily window opens.** Expressed as minutes before *that session's* planned start (`1440` = one day before). Because it is relative to each session, it lands at a different clock time on a day whose session starts later |
| `daily_booking_opens_at` | **The other way, and the authority when it is set.** *(Added 2026-09-16.)* A fixed wall-clock `"HH:MM"`, identical on every working day whatever time that day's session starts — the statement `daily_booking_opens_minutes_before` cannot make. `null` means the clinic uses the offset instead, which is how every clinic behaved before this field existed |
| `daily_booking_opens_days_before` | Which day `daily_booking_opens_at` falls on: `0` that morning, `1` the evening before. Scheduling Spec §7.1 describes exactly those two cases, so it is not a free day count. Ignored when `daily_booking_opens_at` is `null` |
| `daily_booking_closes_minutes_before` | **Superseded as the closing authority.** Per Scheduling Spec §7.2 the daily window closes at the **earliest** of: the session midpoint, an employee stopping intake, or Daily Capacity being reached — and the midpoint close is automatic. This field no longer determines closure. Whether it is repurposed or retired is **UNRESOLVED** — a standalone open question, no longer gated on any deferred data-model pass |
| `allow_patient_time_selection` | Whether patients are offered a time-preference UI at all |
| `status` | **The clinic's MedLink subscription state**, `active` or `inactive`. When `inactive` the clinic disappears from patient booking entirely — patients see `is_available: false` on the public doctor profile. **Read-only here**; it is managed by MedLink administration, not by clinic staff, which is why it is `prohibited` on the update endpoint (§5.2) |

### 5.2 Update configuration

```
PATCH /api/v1/staff/clinics/{clinic}/settings
```

**Access:** any active staff member of that clinic, either role.

| Field | Validation |
|---|---|
| `address_text` | `nullable\|string\|max:255` |
| `latitude` | `nullable\|numeric\|between:-90,90\|required_with:longitude` |
| `longitude` | `nullable\|numeric\|between:-180,180\|required_with:latitude` |
| `contact_phone` | `nullable\|regex:/^\+?[0-9]{8,15}$/` |
| `show_phone_to_patients` | `boolean` |
| `timezone` | `nullable\|timezone` |
| `examination_fee` | `nullable\|numeric\|min:0\|max:99999999.99` |
| `patient_notes` | `nullable\|string\|max:2000` |
| `standard_appointment_duration_minutes` | `integer\|between:5,120` |
| `advance_booking_window_days` | `integer\|between:1,180` |
| `daily_booking_enabled` | `boolean` |
| `daily_booking_opens_minutes_before` | `nullable\|integer\|between:0,2880` |
| `daily_booking_opens_at` | `nullable\|date_format:H:i` — setting it makes it the authority; sending `null` returns the clinic to the offset |
| `daily_booking_opens_days_before` | `integer\|in:0,1` |
| `daily_booking_closes_minutes_before` | `nullable\|integer\|between:0,2880\|lte:daily_booking_opens_minutes_before` |
| `allow_patient_time_selection` | `boolean` |
| `doctor_id`, `governorate_id`, `status`, `clinic_id` | **`prohibited`** |

The prohibited fields are administrative and belong to the system-admin panel. Sending any of them returns `422` — they are not silently ignored. In particular, `status` is the clinic's **subscription** state: staff cannot activate or deactivate their own subscription, so a staff client must not offer a control for it.

The employee's choice of when the daily window opens has **two equivalent shapes, and a clinic uses exactly one**:

- `daily_booking_opens_at` + `daily_booking_opens_days_before` — a fixed clock time, the same on every working day.
- `daily_booking_opens_minutes_before` — an offset counted backwards from the session start; `1440` opens it one day before, a smaller value opens it the same day.

**The clock time wins whenever it is set**, because it is the more specific statement: a clinic that named an hour meant that hour. Clearing it (`null`) hands control back to the offset. Both are valid; MedLink imposes no fixed opening time.

Whichever shape is set, it is what patients see as `daily_booking_opening_time`, computed per session, and it is the same boundary that decides whether a booking is `advance` or `daily` (Spec §2).

`daily_booking_closes_minutes_before` retains its `lte` validation for now, but **it no longer governs closure.** Closure is the earliest of the session midpoint, an employee stopping intake, or Daily Capacity being reached (Scheduling Spec §7.2). Whether this field is repurposed or retired is **UNRESOLVED** — a standalone open question, no longer gated on any deferred data-model pass.

Returns the same shape as §5.1 with `message: "تم تحديث إعدادات العيادة."`.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | Rule violation, or a prohibited field was sent |
| 403 | `FORBIDDEN` | `{clinic}` is not your clinic |
| 404 | `NOT_FOUND` | Unknown clinic id |

---

## 6. Weekly Schedule Templates

Templates define the clinic's recurring weekly working hours. Concrete daily sessions (§7) are generated from them.

### 6.1 List templates

```
GET /api/v1/staff/schedule-templates
```

Ordered Sunday→Saturday, then by start time.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [
      { "id": 7, "day_of_week": "sunday", "start_time": "09:00", "end_time": "13:00",
        "max_patients": 20, "advance_booking_quota": 12 },
      { "id": 9, "day_of_week": "tuesday", "start_time": "16:00", "end_time": "20:00",
        "max_patients": 16, "advance_booking_quota": 10 }
    ]
  }
}
```

### 6.2 Create / update / delete

```
POST   /api/v1/staff/schedule-templates
PATCH  /api/v1/staff/schedule-templates/{scheduleTemplate}
DELETE /api/v1/staff/schedule-templates/{scheduleTemplate}
```

| Field | Validation |
|---|---|
| `day_of_week` | `required\|in:sunday,monday,tuesday,wednesday,thursday,friday,saturday` |
| `start_time` | `required\|date_format:H:i` |
| `end_time` | `required\|date_format:H:i\|after:start_time` |
| `max_patients` | `required\|integer\|between:1,1000` — mandatory. Omitting the key applies the default of **60**; sending an explicit `null` is a validation error, since clearing capacity is the one state with no placement map (Spec §6.3.2) |
| `advance_booking_quota` | `nullable\|integer\|min:0\|lte:max_patients` |
| `clinic_id` | **`prohibited`** |

**Two domain rules enforced here:**

- `advance_booking_quota` is a **maximum ceiling** on advance bookings, not a reserved block, and it cannot exceed `max_patients` (Policy §6). Unused advance capacity flows into the daily scope when the daily window opens.

  **Daily Capacity is measured when the daily window opens** (Scheduling Spec §6.1):

  ```
  Daily Capacity = max_patients − advance appointments actually booked before the window opened
  ```

  It is **not** `max_patients − advance_booking_quota`. The quota bounds how many advance bookings may be taken; it plays no part in computing Daily Capacity. Any advance allocation left unused when the window opens becomes available to daily bookings.

  *Amendment note (2026-08-22): this replaces an earlier planning decision that derived the daily maximum from the quota. That derivation is withdrawn.*
- **Overlapping templates on the same weekday are rejected** with `422`. Overlaps make chronological session selection ambiguous (Policy §8).

```json
{ "day_of_week": "sunday", "start_time": "09:00", "end_time": "13:00",
  "max_patients": 20, "advance_booking_quota": 12 }
```

`PATCH` updates the template and then automatically cascades its snapshot fields to matching already-generated sessions for the same clinic, weekday, and template slot identity, but **only when `session_date` is strictly later than today in the clinic's timezone**. Past sessions are untouched. Today's session is also untouched unconditionally, even if it has not started and has no bookings. The cascaded session snapshot fields are `start_time`, `end_time`, `max_patients`, `advance_booking_quota`, and `consultation_duration_minutes`; `visits.is_over_capacity` on existing appointments is never recomputed.

When that cascade changes already-booked future appointments, the save still completes automatically. Appointments that still fit in the updated future session window receive recalculated `expected_time`; appointments whose original slot no longer exists are postponed through the standard cancel-in-place/new-appointment mechanism. The response includes an informational, non-blocking `schedule_template_cascade` summary that clients may render as a toast after the save:

```json
{
  "success": true,
  "message": "تم تحديث الدوام.",
  "errors": null,
  "data": {
    "template": { "id": 7, "day_of_week": "sunday", "start_time": "10:00", "end_time": "13:00",
      "max_patients": 16, "advance_booking_quota": 10 },
    "schedule_template_cascade": {
      "sessions_affected": 2,
      "appointments_affected": 5,
      "appointments_delayed": 4,
      "appointments_postponed": 1
    }
  }
}
```

`DELETE` soft-deletes the template. Already-generated sessions and their bookings are unaffected by deletion.

| Status | `errors.code` | Condition |
|---|---|---|
| 201 | — | Created |
| 422 | `VALIDATION_FAILED` | `end_time` not after `start_time`; quota exceeds capacity; overlapping template; `clinic_id` sent |
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | Template belongs to another clinic |

---

## 7. Sessions and the Daily Queue

A **session** is one concrete working period on one date, generated from a template. Sessions carry the capacity numbers and the operational status the clinic works against.

### 7.1 The session for a date

```
GET /api/v1/staff/sessions/by-date/{date}
```

**Purpose.** The staff dashboard's landing request: the session your clinic is working on a given day. Returns **one session object**, not a list.

**Access:** `auth:staff`, both roles. Scoped to the caller's own clinic.

`{date}` is `YYYY-MM-DD` and is interpreted in the **clinic's timezone**, so a clinic east or west of the server does not lose or gain a day at the boundary.

> **Replaces `GET /api/v1/staff/sessions?date=…`**, which no longer exists. Staff work one day at a time, so the date belongs in the path and the answer is the session itself rather than a single-element list every client had to unwrap.

| Status | Meaning |
|---|---|
| `200` | The session for that date. **Also returned for a scheduled day whose session row does not exist yet** — see below |
| `404 NOT_FOUND` | Your clinic has **no schedule template** covering that weekday, so there is no working day to open — **or** the date belongs to another clinic. The two are indistinguishable by design, so a probe cannot confirm another clinic's schedule |
| `422 VALIDATION_FAILED` | The date is not `YYYY-MM-DD`. Deliberately distinct from `404`, so a client can tell a bad request from an empty day |

> **Sessions are generated on demand, and this endpoint generates them.** *(Changed 2026-08-26.)* A `SessionVisit` is a concrete working day produced from a weekly template, and nothing pre-generates a calendar. Asking for a date the templates cover therefore **creates the session if it does not exist yet** and returns it with a real id — so `404` now means "that weekday is not scheduled", never merely "nobody has opened this day before". Without this, an ordinary future working day was unreachable and no walk-in could be added to it (§7.9 needs the id in its path).
>
> Generation snapshots `max_patients`, `advance_booking_quota` and the consultation duration onto the session, and **an existing session is returned untouched** — repeat calls return the same id, create nothing, and never rewrite a snapshot, so editing a template afterwards does not reach a day already generated (§6).
>
> **Past dates are never generated.** A templated date in the past with no session row is a day that never ran, and creating one would fabricate history, so those still return `404`.

> **Clinics with two sittings.** The schema permits more than one session per date — the unique key is (clinic, date, start time) — for a clinic running a morning and an evening sitting. This endpoint returns the **earliest by start time**, and generates **every** sitting on the date, not only the earliest — otherwise the later one could never be created, since nothing else reaches it. Reach the second one with §7.2 using its id. If your clinics routinely run two sittings a day, say so: this contract would need to return both.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "id": 812, "clinic_id": 45, "schedule_template_id": 7,
    "session_date": "2026-08-23", "start_time": "09:00", "end_time": "13:00",
    "status": "open", "is_past_planned_end": false,

    "planned_start_at": "2026-08-23T09:00:00+03:00",
    "actual_started_at": null,
    "is_started": false,
    "delay_minutes": 0,
    "can_start": false,

    "capacity": {
      "max_patients": 20, "booked_count": 14, "remaining_capacity": 6,
      "advance_booking_quota": 12, "advance_count": 11, "daily_count": 3,
      "remaining_advance_quota": 1, "over_capacity_count": 0
    }
  }
}
```

#### Session start fields — new in Spec v5

| Field | Meaning |
|---|---|
| `planned_start_at` | The **planned** start, as a full timestamp in the clinic's timezone. A plan, not an event |
| `actual_started_at` | When staff confirmed the doctor actually began. `null` means examinations have **not** started, whatever the clock says |
| `is_started` | Convenience boolean — `actual_started_at !== null` on a live session |
| `delay_minutes` | While unstarted and past the planned start: how late the doctor is, in whole **5-minute floor steps**. Once started: the frozen value carried into the session's delay |
| `can_start` | Whether the Start action (§7.8) would be accepted right now — session is `open`, not yet started, and `now >= planned_start_at`. Drive the button's enabled state from this, not from your own clock arithmetic |

> **`is_over_capacity` has been removed from this payload.** *(Breaking change, Spec v5 §18.3, §20 F2.)* The session-level boolean was redundant with `capacity.over_capacity_count`, was never written to anything but `false`, and gave a second, staler answer to a question the derived count already answers correctly. **Use `capacity.over_capacity_count`.** The per-booking `is_over_capacity` flag on each appointment is a different thing entirely and is retained — see §7.3.

#### `over_capacity_count` is derived, never stored

`capacity.over_capacity_count` is computed from live state on every request:

```
over_capacity_count = max(0, active booked visits − max_patients)
```

It changes the instant a booking is created or cancelled, and it is **not a database field**. Do not cache it, and do not reconcile it against any per-booking flag — they measure different things (§7.3).

### 7.2 Session detail by id

```
GET /api/v1/staff/sessions/{sessionVisit}
```

**Retained** for an already-known id: it is how the queue screen reloads its header without re-deriving the date, and the only way to reach a clinic's second sitting on a date. Same payload as §7.1.

**Access:** `auth:staff`, both roles, own clinic. A cross-clinic id is refused.

`max_patients` and `advance_booking_quota` are the values **snapshotted onto the session when it was materialized**, not the template's current values — so editing a template never retroactively changes a day already in progress.

Counter semantics, stated so clients do not recompute them:

- `booked_count` — active, non-cancelled, non-soft-deleted appointments.
- `remaining_capacity` — `max_patients − booked_count`. **Always a number**: capacity is mandatory, so there is no unlimited session. May be negative when over-capacity additions exist.
- `advance_count` / `daily_count` — `booking_channel` breakdown, **for counting and reporting only**. Per Spec §3 the channel never affects ordering.
- `remaining_advance_quota` — §6 ceiling reporting. It reports headroom; it reserves nothing.
- `over_capacity_count` — **live and total-based:** `total active − max_patients`, reported as `0` rather than negative (Spec §18.2). Distinct from the per-booking `is_over_capacity` flag, which is immutable history (§18.3).
- `is_past_planned_end` — informational only. Per Spec §15 the planned end is **not** a deadline; `true` blocks nothing and raises no warning.

### 7.3 Viewing a session's bookings — the patient queue

```
GET /api/v1/staff/sessions/{sessionVisit}/visits
```

> ### This is the endpoint used to view all patient bookings for a specific session.
>
> There is no other endpoint that lists a session's patients. It is the data source for the "Today's Queue" screen on both mobile and web.

**Access:** any active staff member of that clinic, either role.

| Query parameter | Validation |
|---|---|
| `status` | `nullable\|in:booked,called,in_progress,completed,no_show,cancelled,deferred` |
| `include_cancelled` | `nullable\|boolean` — default `false` |

#### Queue ordering — read this before building the screen

Appointments are returned **ordered strictly by `internal_queue_number` ascending**, with one exception *(Amended 2026-10-05, Spec v11)*: an appointment that has **released its place** — a patient examined out of turn, rule 9 — holds no position, so it is listed **after everyone who has one**, as a row with no key would be, and reports `internal_queue_number: null`. The response field `ordering` still reads `internal_queue_number_asc`. The rules below follow from Policy §3, §11 and §16.1 and, for rule 9, from Scheduling Spec v11:

1. **One unified queue per session.** `booking_channel` is *never* part of the sort. Advance and daily patients are interleaved in a single sequence. Do not group or sort by channel — doing so would show a different order than the clinic is working.
2. **Numbers are stable.** Once assigned, a patient's number never changes. Reading this endpoint, cancelling an appointment, and every session lifecycle action all leave existing numbers untouched. *(Amended 2026-10-05, Spec v11: the one exception is a patient **examined out of turn**, who releases their **own** number — rule 9. No other patient's number is ever touched, by that or by any other action.)*
3. **The sequence may contain gaps.** A cancelled, no-show or postponed-away appointment is a **record only** *(Amended 2026-10-05, Spec v8 — previously it kept its number)*: it keeps its row and its key but **its `queue_number` is `null`**; the number returns to the place and goes to whoever next occupies it. Cancellation is a status change, not a deletion. Cancelled rows are excluded unless `include_cancelled=true`, so a `queue_number` sequence of `1, 2, 4, 5` is a normal, correct response. **Display `queue_number`, and render it exactly as given. Never use the array index as the displayed number, and never renumber to close a gap.** A cancelled row returned with `include_cancelled=true` has `queue_number: null`; do not render a number for it. *(Amended 2026-10-05, Spec v11: a patient **examined out of turn** is one more source of gaps — they keep their row but release their number, rule 9.)*
   > **`internal_queue_number` is not a display value.** It is the raw internal ordering key, which runs in **steps of 1000** with insertions landing between (`1000, 1500, 2000, …`, Spec §8.2). It exists so a client can sort and locate an insertion correctly; showing it to a user would present `2000` as a patient's number. Sort by it, display `queue_number`.
4. **Two distinct values exist, and only one of them orders the queue.** `internal_queue_number` is the **internal ordering key** — it is the sort authority and the only thing that determines order. `queue_number` is the **stable patient-facing integer**, an identity rather than a sort field. Never sort by `queue_number`, and never sort by `expected_time` (Scheduling Spec §12.7). *(Amended 2026-10-05, Spec v11: `internal_queue_number` is **nullable** — it is `null` for a patient examined out of turn, rule 9. Sort nulls **last** and never assume it is non-null.)*
5. **`queue_number` is normally present from the moment of booking.** *(Changed in Spec v5.)* It is assigned **at booking creation**, in the same request that creates the appointment. It is `null` in three cases: a patient **inserted between two appointments that already hold numbers**, who has no number of their own to take (Scheduling Spec §5); a **vacated** appointment — cancelled, no-show or postponed away — which gave its number back to the place *(Spec v8)*; and, *(Amended 2026-10-05, Spec v11)*, a patient **examined out of turn**, who released their own number when they went in ahead of others who were still waiting (rule 9) — in the room and after completion alike. Render an unnumbered patient by position, never with a placeholder number — a patient must never be shown a number that later changes. **Choose the wording by `status`:** a *waiting* appointment (`booked`, `deferred`, legacy `called`) without a number is shown as "the number is assigned when called"; an `in_progress` or `completed` appointment whose `queue_number` **and** `internal_queue_number` are both `null` was examined out of turn — show a dash, optionally with a short note, and **never** the "assigned when called" wording; a vacated row (`cancelled`, `no_show`) is shown as a dash.
   > **Known open gap (this operational-model change).** Spec §5 says this patient "receives their number when called." There is no "call" step any more (§8.1), and no code path — before or after this change — has ever actually assigned a `queue_number` at that or any later moment; a gap-inserted patient's number stays `null` for the life of the appointment today. This is a pre-existing gap between the specification's wording and the implementation, left unresolved by this change rather than guessed at — see [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md) §"Known gaps" for the decision this needs.
6. **There is no queue run.** *(Removed in Spec v5.)* Earlier revisions of this document said numbers were assigned by a queue run at session start. **That mechanism no longer exists.** Session start (§7.8) assigns no number, changes no number, and inspects none. Do not describe the queue as "running" at session start, and do not describe it as running when the Daily window closes either — neither was ever true of the current design.
7. **Two insertion mechanisms exist, and only one has a cap.** A Daily booking claims the next available slot in the placement pattern — no limit, bounded only by Daily Capacity (Spec §8.4). A staff-directed insertion at a chosen time is capped at **3 per gap** between the same two originally-adjacent appointments; a 4th is rejected with a clear error (Spec §8.5). Mid-queue insertions of either kind are interleaved by the internal key, appearing in the correct place without any existing value changing.
8. **`current_patient` is a convenience projection, additive to this response.** *(New — this operational-model change.)* It is the one appointment in `items` whose `status` is `in_progress` (there is never more than one — §8.1a enforces it), or `null` if none. Use it to render the pinned current-patient card without re-scanning `items`; `items` itself is unchanged and still carries every matched appointment in the same order as before. *(Amended 2026-10-05, Spec v11: a patient examined out of turn is the `current_patient` like any other, with `queue_number`, `internal_queue_number` and `expected_time` all `null`.)*
9. **A patient examined out of turn leaves the queue's order.** *(New — Scheduling Spec v11, 2026-10-05; the action itself is §8.1a.)* "Out of turn" means that at least one other appointment still waiting (`booked`, `deferred` or legacy `called`) has a **smaller internal key** than the examined one — judged on the key alone, never on `queue_number` or `expected_time`. Such a patient becomes `in_progress` as the **same appointment** (same `id`, same history, same SSE stream) but **releases their place and their number**: `queue_number` is `null` and `internal_queue_number` is reported as `null`, for the rest of the appointment's life, including once `completed`. A patient who is simply next in line — including a late, `deferred` patient who is first — is **not** out of turn and keeps number and key exactly as before.
   - **Listing.** Released rows come **after everyone who has a position**. The row still carries its old key internally — the next booking may share it — which is why it is not reported: it would show two appointments at one position.
   - **The place becomes a vacated place** (Spec §8.3.2). It still reserves one consultation duration, so nobody behind it moves earlier; it still counts toward the 3-per-gap insertion cap; and the next booking with no time given may take it. A numbered place hands its **own number** to its next occupant; a released gap-insertion place is reusable by staff only and stays unnumbered. Nobody else is renumbered or re-keyed, and nobody is pulled forward.
   - **Capacity is unchanged.** The patient in the room still counts in `booked_count`, so releasing a place frees **no seat** — unlike a cancellation. A booking into the freed place is +1; on a full session a patient is refused and staff are asked to confirm (`OVER_CAPACITY_CONFIRMATION_REQUIRED`), exactly as for any booking. `is_over_capacity` is untouched: it is the same row.
   - **They cannot go back to waiting.** `PATCH …/status` with `deferred` is refused for them (§8.1). "Did not attend" (`no_show`) and `completed` still work, and so does postponing the in-room patient (§7.7: cancelled in place, a new later appointment with a new number).

#### Booking origin vs booking channel

These are **independent** (Policy §2) and both are returned:

- `booked_by_staff` — *who created it*. `null` means the patient self-booked; an object means a staff member entered it.
- `booking_channel` — *when it was created* relative to the daily window: `advance` or `daily`.

A secretary-entered booking can be either channel. Do not infer one from the other.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "session": { "id": 812, "session_date": "2026-08-21", "start_time": "09:00",
                 "end_time": "13:00", "status": "open" },
    "ordering": "internal_queue_number_asc",
    "current_patient": {
      "id": 9002,
      "internal_queue_number": 2000,
      "queue_number": 2,
      "expected_time": "2026-08-21T09:15:00+03:00",
      "status": "in_progress",
      "patient": { "id": 733, "full_name": "رنا العلي", "phone": "+963944556677",
                   "gender": "female", "date_of_birth": null },
      "attendee_name": "والدة المريضة",
      "booking_channel": "daily",
      "is_over_capacity": false,
      "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" },
      "booked_at": "2026-08-21T07:41:03+03:00",
      "checked_in_at": "2026-08-21T09:15:00+03:00",
      "called_at": null,
      "started_at": "2026-08-21T09:21:30+03:00",
      "ended_at": null,
      "cancellation_reason": null
    },
    "items": [
      {
        "id": 9001,
        "internal_queue_number": 1000,
        "queue_number": 1,
        "expected_time": "2026-08-21T09:00:00+03:00",
        "status": "completed",
        "patient": { "id": 501, "full_name": "سامر خليل", "phone": "+963991112233",
                     "gender": "male", "date_of_birth": "1988-04-12" },
        "attendee_name": null,
        "booking_channel": "advance",
        "is_over_capacity": false,
        "booked_by_staff": null,
        "booked_at": "2026-08-16T10:22:41+03:00",
        "checked_in_at": "2026-08-21T08:52:00+03:00",
        "called_at": "2026-08-21T09:03:00+03:00",
        "started_at": "2026-08-21T09:04:10+03:00",
        "ended_at": "2026-08-21T09:18:55+03:00",
        "cancellation_reason": null
      },
      {
        "id": 9002,
        "internal_queue_number": 2000,
        "queue_number": 2,
        "expected_time": "2026-08-21T09:15:00+03:00",
        "status": "in_progress",
        "patient": { "id": 733, "full_name": "رنا العلي", "phone": "+963944556677",
                     "gender": "female", "date_of_birth": null },
        "attendee_name": "والدة المريضة",
        "booking_channel": "daily",
        "is_over_capacity": false,
        "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" },
        "booked_at": "2026-08-21T07:41:03+03:00",
        "checked_in_at": "2026-08-21T09:15:00+03:00",
        "called_at": null,
        "started_at": "2026-08-21T09:21:30+03:00",
        "ended_at": null,
        "cancellation_reason": null
      }
    ],
    "counts": { "total": 14, "booked": 11, "completed": 1, "in_progress": 1,
                "no_show": 1, "cancelled": 0, "deferred": 0 }
  }
}
```

`patient.phone` is included because staff need to call patients. This is unrelated to the clinic's `show_phone_to_patients` setting, which governs the *clinic's own* number on the public profile.

`attendee_name` is set when someone other than the patient attends — display it alongside the patient name.

#### Expected Time

`expected_time` is returned per appointment. It is **derived** information — recalculated from session state, never stored as truth, and never a sort field (Scheduling Spec §12).

The rule that governs every client decision about it: **`expected_time` may stay the same or move later; it never moves earlier.** A value already shown to a patient will not be replaced by an earlier one. Do not build any UI that assumes an appointment can be pulled forward, and do not compute it locally — the server derives it from the average consultation duration, the approved distribution, and accumulated delay.

Cancellations, no-shows, unfilled gaps, and unusually fast consultations **advance nobody**. An out-of-turn consultation ("consult this patient now", or an emergency) is counted once, through the next normal completion — never as an immediate second recalculation (Scheduling Spec §12.5). **(Superseded in part, 2026-10-05, by Spec v11 §12.2a — see "Examined out of turn" below.)** For a patient who is examined out of turn **and is a recorded appointment**, the consultation is now reflected **immediately**; the sentence above still holds for an emergency treated outside the queue and not recorded as an appointment (§14.1).

**Available from the moment of booking.** *(Changed in Spec v5.)* `expected_time` is computed when the appointment is created, not at any later batch event, so it is a real value on every appointment in this list — including appointments in a session that has not started yet.

**A delayed start shows up here — only where it actually reaches an appointment.** *(Amended 2026-10-05, Spec v9 (2026-10-05, `SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a).)* If the planned start has passed and nobody has pressed Start (§7.8), the accruing delay is a **floor**: the first appointment cannot begin before `planned start + delay`, the cascade carries the lateness to whoever it overlaps and no further, and an appointment whose own time is still ahead keeps it until the clock reaches it. An appointment booked while the session was already late keeps the time it was promised (`slot nominal + delay`, stored as its `requested_slot_time`), and a booking made with no delay running keeps its slot time. Nothing moves earlier as the clock advances. Staff see the same times the patients do. *(Superseded wording: "every `expected_time` in the session already carries the accruing delay".)*

#### Examined out of turn — the room-busy floor *(New — v11, 2026-10-05; Scheduling Spec §12.2a, §12.5, §12.6, §14.1)*

A patient examined out of turn (rule 9) occupies **the room but no place**, so for as long as the consultation lasts — and for at least one consultation duration `D` even if it is quicker, so nobody is shown an earlier time than while it was running — no waiting appointment can start before the room is free. The cascade applies that moment as a **floor** (`roomBusyUntil`, derived on read and never stored) only to places that still have someone waiting or in the room: it pushes later **only the appointments whose slot overlaps the consultation window** (even if their own time has not "arrived" yet), the push chains through consecutive places — a vacated or released place keeps its `D` — and an **unclaimed position absorbs it and stops the cascade**, so later appointments move only if the delay actually reaches them. Nothing ever moves earlier, and the examined patient publishes **no** `expected_time` (`null`); `D` is the session's `consultation_duration_minutes` snapshot.

**Reference case** (the basis of golden scenarios S1–S5 in [`MOBILE_STAFF_API_SSE_CHANGES.md`](./MOBILE_STAFF_API_SSE_CHANGES.md)): `D` = 15 min, planned start 09:00, started on time, clock 09:20. Queue: p1 `completed` (ended 09:12), p2 `no_show` (a vacated place), p3 `booked` #3 (09:30), p4 `booked` #4 (09:45), p5 `booked` #5 (10:00), p6 never booked (an unclaimed position), p7 `booked` #7 (10:30), p8 `booked` #8 (10:45). Staff press "Examine now" on p5 — p3 and p4 wait ahead, so it is out of turn:

| Appointment | Before | After |
|---|---|---|
| p3 | 09:30 | **09:35** |
| p4 | 09:45 | **09:50** |
| p5 (the patient in the room) | 10:00 | none — `expected_time: null`, `queue_number: null`, `internal_queue_number: null` |
| p5's released place, for whoever books it | — | **10:05** |
| p7 (after the empty p6) | 10:30 | 10:30 — the unclaimed position absorbs the push |
| p8 | 10:45 | 10:45 |

If p6 were booked, nothing would absorb the push: p6 → 10:20, p7 → 10:35, p8 → 10:50. A new booking with no time given at 09:20 takes the freed place: **`queue_number` 5, internal key 5000, shown 10:05** (p2's vacated place is skipped, because its cascaded time 09:15 has elapsed).

*Known conservative limit.* In a fully packed queue the lateness also runs through the released place, because that place keeps holding `D` until someone takes it and published times are not stored — the price of the never-earlier rule.

#### Per-appointment `is_over_capacity` — immutable history

Each appointment carries `is_over_capacity`. **It is not the session's current state**, and the two must never be reconciled against each other:

| | `is_over_capacity` (per appointment) | `over_capacity_count` (per session, §7.1) |
|---|---|---|
| Nature | Immutable snapshot taken at creation | Live derived value |
| Computed | Once, inside the creating transaction | On every read |
| Changes later | **Never** | Whenever active bookings change |

*(Defined precisely in Spec v5 §18.3. v1–v4 called it "historical fact" without ever saying which fact.)* It is `true` when, at the instant that appointment was created, the session's active booking count **including it** exceeded `max_patients` — a strict `>`, so an appointment landing exactly at capacity is not flagged. It is `false` when the session has no configured capacity.

It **never** changes afterwards: not when another appointment is cancelled, not when another is created, not when `max_patients` is edited, not when the queue changes. A session can therefore hold `true`-flagged appointments while its live `over_capacity_count` is `0` — that is correct and expected, not a bug. Display it as history ("this booking exceeded capacity when it was made"), never as "this session is over capacity now".

### 7.4 Session lifecycle — pause and resume

```
POST /api/v1/staff/sessions/{sessionVisit}/pause
POST /api/v1/staff/sessions/{sessionVisit}/resume
```

**Access:** `auth:staff`, both roles, own clinic. Throttle `api-write`. No request body.

**`pause` changes one column and nothing else** — no postponement, no renumbering, no internal-key change, no `expected_time` rewrite. `resume` does the same, **except** it also auto-admits the next eligible patient if the room is free, exactly like Start (§7.8) — see [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md). Neither action ever renumbers or re-keys anyone.

| Action | Transition | Meaning |
|---|---|---|
| `pause` | `open → paused` | Temporary halt — the doctor stepped out. Existing appointments are untouched; new bookings are refused while paused |
| `resume` | `paused → open` | Resume intake. **Auto-admits** the next eligible waiting patient (lowest internal key among `booked`/`deferred`/legacy-`called`) if no appointment is currently `in_progress` |

**Repeating an action is refused, not re-applied.** Pausing an already-paused session returns `409 SESSION_NOT_ACTIVE` with the current status, so a double-tap or a retried request cannot produce two transitions. Each action takes a row lock, so two devices pressing the same button serialise.

```json
{
  "success": true, "message": "تم إيقاف الجلسة مؤقتاً.", "errors": null,
  "data": { "id": 812, "status": "paused", "updated_at": "2026-08-23T11:02:14+03:00" }
}
```

```json
{
  "success": false,
  "message": "لا يمكن تنفيذ هذا الإجراء على الجلسة الحالية.",
  "data": null,
  "errors": { "code": "SESSION_NOT_ACTIVE",
              "details": { "current_status": "completed", "attempted_action": "resume" } }
}
```

**Client behaviour on `409`:** re-fetch §7.2 and re-render rather than retrying.

#### Intake controls *(web: removed 2026-10-06; v11 text kept for the mobile app)*

The web dashboard's home page **no longer carries a pause / resume control**. v11 (2026-10-05) added one, top-left above the current-patient card; it was removed on 2026-10-06 by product decision. **Nothing in this section's contract changed**: both endpoints, their transitions, errors and the interruption accounting are exactly as above, and the Flutter app is unaffected. On the web, a session paused from another client is still shown by the session chip («الاستقبال متوقف مؤقتاً»), and can be resumed — together with examining a patient — through "Examine now" with `confirm_session_activation` (§8.1a).

What follows is how a client that **does** offer the control (the Flutter app) should behave; it is no longer a description of the web:

- **Shown only while the session is running:** `is_started` is `true` and `status` is `open` or `paused`. Before Start there is nothing to pause, and a `completed` or `cancelled` day has nothing to resume. The label comes from the server's `status` — "pause" while `open`, "resume" while `paused` — never from a local toggle, so two devices always agree.
- **Pause is confirmed by the user first**, because it blocks every new booking — patient and staff alike — and the interruption is added to the session's delay when it resumes (Scheduling Spec §14.2). The wording the web used: «إيقاف الاستقبال مؤقتاً؟ — لن يُقبل أي حجز جديد أثناء الإيقاف، وتُضاف مدة الإيقاف إلى تأخير المواعيد عند الاستئناف.»
- **Resume needs no confirmation** — it is the recovery action — and **auto-admits** the next waiting patient if the room is free, as described above.
- A repeat of either action is refused `409 SESSION_NOT_ACTIVE`: re-fetch, do not retry.
- "Examine now" (§8.1a) can also **start or resume the session without admitting anyone first** when the employee confirms with `confirm_session_activation`; that is how a patient chosen by name goes in ahead of the automatic choice.

### 7.5 Session completion — automatic, never manual

**There is no completion endpoint.** `POST /sessions/{sessionVisit}/complete` has been **removed** and returns `404`. A session cannot be completed by request, and `SessionVisitPolicy::complete()` denies every actor unconditionally.

A session moves to `completed` **only by derivation**, evaluated automatically after any appointment status change or cancellation, **and** by a periodic sweep (below). All of the following must hold:

1. The session is `open` or `paused`.
2. The session has **at least one** appointment. An empty session is never completed — otherwise every unbooked future session would close the moment anything touched it.
3. **No appointment is in a non-terminal state.**
4. **The planned `end_time` has passed.** *(Added 2026-09-20 — see the version history below.)*

#### Terminal vs non-terminal appointment states

| Set | States | Meaning |
|---|---|---|
| **Non-terminal** | `booked`, `called`, `in_progress`, `deferred` | The clinic still owes this patient a consultation. **Any one of these keeps the session open** |
| **Terminal** | `completed`, `no_show`, `cancelled` | A final outcome is recorded; the appointment will not be worked again |

`deferred` is non-terminal on purpose. Spec §10 defines it as *turn passed, patient present and waiting* — the patient is physically in the waiting room. Treating it as finished would close the day out from under them.

#### What completion does and does not depend on

- **The clock now matters for one direction, not the other.** *(Amended 2026-09-20.)* A session past its scheduled end with work outstanding still stays open indefinitely, with no deadline and no warning raised — that half of Spec §15 is unchanged. But a session whose work finishes **before** its scheduled end no longer completes immediately: it waits, staying `open` (or `paused`) with every appointment terminal, until the planned end arrives — at which point it completes with no further staff action.
- **Not a person's judgement.** Removing manual completion is still the point: it makes "day closed while a patient waited" unrepresentable, in both directions.

#### Two triggers, one derivation

- **Appointment-triggered** (unchanged in shape): evaluated inside the same transaction as the triggering appointment write, whenever a status changes or an appointment is cancelled. Sufficient on its own whenever the planned end has already passed by the time the last appointment turns terminal — completion happens immediately, exactly as before this amendment.
- **Clock-triggered** (new): a session can reach "every appointment terminal" **before** its planned end, in which case nothing appointment-shaped happens later to re-evaluate it once the clock catches up. A scheduled sweep (`sessions:complete-finished`, every minute) re-runs the identical derivation against `open` sessions with no non-terminal appointment remaining. **Paused sessions are not swept** — pausing means the day is temporarily not running, not finished. `resume()` does not itself re-evaluate completion; it only returns the session to `open`, which makes it eligible for the sweep again — so a paused session in this state completes on the very next tick after being resumed, not at the instant of resuming.

Both triggers ask the exact same three-plus-one-condition question above; neither is a second source of truth, and the sweep is a no-op for any session not genuinely eligible.

#### Atomicity

Each evaluation, from either trigger, runs inside its own transaction and takes a row lock on the session before counting. Two staff members finishing the last two appointments concurrently therefore serialise: the second sees the first's write, and exactly one completion occurs. Re-evaluating an already-completed session is a no-op, and a `cancelled` session is never reclassified as `completed`.

#### How a client learns about it

Both `PATCH /visits/{visit}/status` (§8.1) and `POST /visits/{visit}/cancel` (§8.2) return the owning session's resulting state alongside the appointment, so no extra request is needed:

```json
{
  "success": true, "message": "تم تحديث حالة الموعد.", "errors": null,
  "data": {
    "visit": { "id": 9002, "internal_queue_number": 2000, "queue_number": 2, "status": "completed", "…": "…" },
    "session": { "id": 812, "status": "completed" }
  }
}
```

Seeing `session.status: "completed"` means the day is finished — render it as such.

> **Note the shape change.** §8.1 and §8.2 previously returned the appointment at the top of `data`; it is now nested under `data.visit`, with `data.session` beside it.

### 7.6 Cancel the day

```
POST /api/v1/staff/sessions/{sessionVisit}/cancel-day
```

**Purpose.** The doctor cannot work today. Records a cancellation adjustment and cancels the day's outstanding appointments.

**Access:** `auth:staff`, both roles, own clinic.

| Field | Validation |
|---|---|
| `action` | `required\|in:cancel_day` |
| `reason` | `required\|string\|max:255` |

`action` accepts **only** `cancel_day`. Postponing — moving patients to another date — is a different operation with its own route and its own contract: see §7.7. Cancelling the day moves nobody.

Only non-terminal appointments are cancelled; already-completed ones keep their recorded outcome. Nobody else is renumbered: each cancelled row becomes a record with `queue_number: null` *(Spec v8)* and the sequence legitimately gains gaps until the place is reused.

```json
{
  "success": true, "message": "تم إلغاء دوام اليوم.", "errors": null,
  "data": { "session": { "id": 812, "status": "cancelled" },
            "adjustment": { "id": 55, "action": "cancel_day", "reason": "ظرف طارئ للطبيب",
                            "occurred_at": "2026-08-23T08:10:00+03:00" },
            "cancelled_visits_count": 14 }
}
```

Patients are **not** automatically moved to another day. Notification delivery is out of scope pending the notification specification.

### 7.7 Postpone appointments

```
POST /api/v1/staff/sessions/{sessionVisit}/postpone
```

*(Rule approved in Scheduling Spec v6 §11a; contracted here in v7. This section previously read "Postponement — specified" and ended in a to-do list; the route, request schema, and error codes below replace it.)*

**Purpose.** Move one appointment, or a group of them, **later** — within the same day or to a different day. Implements user stories US-S12, US-S13, and the postpone half of US-S22.

**Access:** `auth:staff`, both roles, own clinic only. **`Idempotency-Key` header: required** — the different-day path creates bookings, so §2's contract governs it by definition.

Postponement introduces **no new placement machinery.** It reuses the routes of §7.3 and the numbering rules already documented there. It also introduces **no new storage**: `session_adjustments` already carries the `postpone_selected` and `postpone_day` actions, and `adjustment_affected_visits` already carries `new_queue_number` and `new_session_visit_id` (Spec §20.4).

#### Request

| Field | Validation |
|---|---|
| `mode` | `required\|in:single,group` |
| `visit_id` | `required_if:mode,single\|integer`. Must be an appointment of `{sessionVisit}` |
| `from_time` | `required_if:mode,group\|date_format:H:i`. Start of the selected range |
| `to_time` | `nullable\|date_format:H:i\|after:from_time`. **Null means "to the end of the session"** — the "everything from 12:00 onward" selection |
| `target_session_id` | `nullable\|integer`. **Its presence is the same-day / different-day discriminator.** Must belong to the same clinic, be **`open`**, and fall strictly later than the source session |
| `target_time` | `required_if:mode,single\|date_format:H:i` for a same-day move; `nullable` when `target_session_id` is present, in which case the target session's own placement decides |
| `shift_minutes` | `required_if:mode,group\|integer\|min:1` for a same-day shift; `prohibited` when `target_session_id` is present |
| `confirm` | `boolean`, default `false`. See the confirmation exchange below |
| `confirm_schedule_drift` | `boolean`, default `false`. Accepts a placement that differs from the requested time (see **Placement confirmation** under §7.9). Echo the `placement_time` you were shown as `confirmed_placement_time` |
| `confirmed_placement_time` | `nullable\|date`. The `errors.details.placement_time` the confirmation was shown for; honoured only if the placement recomputed under lock still lands at that time |
| `confirm_advance_quota` | `boolean`, default `false`. Different-day only — accepts an Advance booking past the target's Advance quota (§7.9) |
| `confirm_over_capacity` | `boolean`, default `false`. Different-day only — the re-booking is subject to the target's capacity rules exactly as §7.9's booking is |

#### The four shapes

Read this table rather than inferring the combinations from the `required_if` chains above.

| `mode` | Day | You send | What happens |
|---|---|---|---|
| `single` | Same | `visit_id`, `target_time` | Cancelled in place, re-placed later in this session. **New** `queue_number` |
| `single` | Different | `visit_id`, `target_session_id`, optional `target_time` | Cancelled here, re-booked there. **New** `queue_number` by the target's rules |
| `group` | Same | `from_time`, optional `to_time`, `shift_minutes` | One offset applied to each appointment's own time. Relative order preserved; each gets a **new** `queue_number` |
| `group` | Different | `from_time`, optional `to_time`, `target_session_id` | The range is cancelled here and re-booked there under that session's ordinary rules |

#### One mechanism, both cases

*(Rewritten 2026-09-12 for Spec v6.2. This section previously said same-day postponement returned `501`; it is now implemented.)*

A postponement never moves an appointment's position. In **both** cases the original appointment is **cancelled in place** — keeping its internal ordering key and **giving up its `queue_number`** *(Spec v8; it is a vacated place, Spec §8.3.2)* — and a second appointment takes the new position.

That single decision is what makes the never-earlier rule hold with nothing stored. The vacated key stays in the session's ordered keys, so every appointment behind it keeps its rank and its published `expected_time` (§7.3, Spec §13). Moving the row instead would delete a rank from the middle of the list and pull everyone after it **earlier** — the one outcome Spec §11a.4 forbids.

| | Same day | Different day |
|---|---|---|
| Original appointment | `cancelled`, keeps its key, `queue_number` becomes `null` | `cancelled`, keeps its key, `queue_number` becomes `null` |
| New `queue_number` | **New**, by this session's rules | **New**, by the target's rules |
| `booking_channel` | **Carried across unchanged** | Recomputed — it is a new booking there (Spec §11a.2b) |
| `is_over_capacity` | **Carried across unchanged** | Recomputed for the target session |
| Capacity re-checked | **No** — the patient is already counted here | **Yes**, under the target's rules |

**A postponed patient always receives a new number.** Spec v6.2 withdrew v6's same-day exception because the vacated row then had to keep its own number to keep reserving it. Spec v8 removed that obstacle — the vacated row now gives its number up and keeps only its key — but retained the rule as an explicit choice: same day or different day, the patient gets a new number, and is never handed back their own just-vacated place. Nothing is changed silently — postponement requires explicit confirmation.

**The vacated place keeps reserving its time, and is reused only by a new booking.** *(Amended 2026-10-05, Spec v8.)* Nothing pulls anyone forward into it: it still consumes one consultation duration in every later appointment's `expected_time`. A later booking with no time given may occupy it (the first empty place whose cascaded expected time has not elapsed): a canonical position's occupant takes that position's number; a vacated gap-insertion place is reusable by a staff booking only and stays unnumbered, and a postponement's re-booking never takes it. Staff may also fill it deliberately — by "Consult this patient now" (§8.1), or by adding a patient at a typed time, which lands as a gap insertion and pushes the appointments behind it **later**.

#### Placement — the same routes

Routed per Spec §8.3. Postponement always names a target, so only two of the three routes in §7.9 apply — there is no "no time supplied" case:

| The new position falls… | Route | Capped? |
|---|---|---|
| where an **unclaimed position** of the placement map lies between the neighbours (the time is located among the published appointments, Spec §8.3 — v10) | Slot claim | No |
| **between or inside appointments** (located among the published appointments, Spec §8.3 — v10), with no unclaimed position there | Gap insertion | **Yes — 3 between the same two neighbours.** A 4th returns `422` |

A gap insertion never renumbers the neighbours, so the inserted appointment has no number of its own and receives one when called: its `queue_number` **and** its `position` come back `null`. That is the route's defined outcome, not a failure — show the approved copy, never a placeholder and never the array index.

**No other patient is renumbered or re-keyed, ever.** Gaps left behind in the number sequence are legitimate and are not closed up (§7.3 rule 4).

#### Different day — cancel and re-book

A different-day postponement does **not** move the existing row to another session. The source appointment is **cancelled** and a **new** appointment is created in the target, because the target's capacity, channel, and placement rules must be evaluated as they are for any other booking — including refusing it when the target cannot take it.

This is also why the target must be **`open`** rather than merely not-finished: the re-booking is an ordinary booking, and an ordinary booking is refused by a `paused` session. A paused target returns `409 SESSION_NOT_ACTIVE` like any other booking would. The **source** may be `paused` — pausing intake is not the same as ending the day.

This is also why the row cannot simply move: `is_over_capacity` is an immutable snapshot of the capacity state **at the moment its own appointment was created** (§7.3), so a row carried into another session would carry a snapshot belonging to a session it no longer sits in.

The response therefore reports both identities — `source_visit_id` and the new `visit_id`. Clients holding the old id must follow the new one.

#### The confirmation exchange

Postponement follows the same shape as the over-capacity flow in §7.9: the first request describes what will change, and the change is applied only on an **explicit confirmation flag**.

**First request, `confirm: false`** → `409` with the change described, so the employee decides against facts rather than against a guess:

```json
{
  "success": false,
  "message": "يرجى تأكيد تأجيل هذه المواعيد.",
  "data": null,
  "errors": {
    "code": "POSTPONE_CONFIRMATION_REQUIRED",
    "postponement": {
      "mode": "group",
      "affected_count": 3,
      "visits": [
        { "visit_id": 9042, "queue_number": 15,
          "expected_time": { "from": "2026-08-23T12:00:00+03:00",
                             "to":   "2026-08-23T12:45:00+03:00" } }
      ]
    }
  }
}
```

`from` is the appointment's currently published `expected_time`; `to` is what it becomes. Show the employee both, so no arithmetic is left to the interface, and require an explicit Confirm — **never auto-retry with `confirm: true`**, and never resubmit a confirmed request without a fresh human decision.

**Retry with `confirm: true`** → the postponement is applied. Placement and capacity are **recomputed under a row lock on the session** at that moment; your earlier preview is not trusted, so the final positions may differ from the warning if the session changed in between.

A different-day move can require **two** confirmations, and they are deliberately separate: `confirm` accepts the postponement, `confirm_over_capacity` accepts exceeding the target's capacity. One flag accepting both would make the capacity decision implicit, which §7.9 forbids.

**Reuse the same `Idempotency-Key` for the confirmation.** Only successful responses are stored (§2), so the `409` leaves no record and the confirmed retry is not a payload conflict. Minting a new key also works; what must not happen is treating the `409` as a dead end.

**No actor is recorded** and no audit trail is kept, consistent with §7.8 and Scheduling Spec §19.

#### All or nothing

A group in which **any** member fails applies to **nobody**. None of the rejections below is silently adjusted, partially applied, or forced through.

#### Response — `200`

```json
{
  "success": true, "message": "تم تأجيل المواعيد.", "errors": null,
  "data": {
    "session": { "id": 812, "status": "open" },
    "adjustment": { "id": 61, "action": "postpone_day",
                    "occurred_at": "2026-08-23T11:40:00+03:00" },
    "affected_count": 2,
    "affected": [
      { "visit_id": 9042, "source_visit_id": null, "source_status": null,
        "session_visit_id": 812, "position": 19, "queue_number": 15,
        "expected_time": "2026-08-23T12:45:00+03:00" },
      { "visit_id": 9110, "source_visit_id": 9051, "source_status": "cancelled",
        "session_visit_id": 815, "position": 7, "queue_number": 7,
        "expected_time": "2026-08-24T10:30:00+03:00" }
    ]
  }
}
```

`source_visit_id` and `source_status` are `null` for a same-day move, where the appointment keeps its identity. `position` and `queue_number` are `null` for a gap insertion, as described above.

`adjustment.action` is `postpone_selected` for `mode: single` and `postpone_day` for `mode: group`.

> **Patients have no equivalent.** Postponement is staff-only. A patient cannot postpone their own appointment and no patient-facing route does so; their action remains cancellation (Spec §11a.5). A patient whose appointment is postponed simply sees their `expected_time` move later.

#### Errors

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `POSTPONE_CONFIRMATION_REQUIRED` | `confirm` is `false`. Carries the preview shown above |
| 409 | `POSTPONE_WOULD_MOVE_EARLIER` | The target is earlier than an affected appointment's already-published `expected_time`. Nothing in MedLink moves a patient earlier than the time they were given |
| 409 | `SESSION_NOT_ACTIVE` | The source or target session is `completed` or `cancelled`. `details.attempted_action` is `postpone` |
| 409 | `VISIT_ALREADY_FINISHED` | An affected appointment is `completed` or `no_show`. A `cancelled` appointment is not postponable either, but a group range simply does not select one |
| 409 | `OVER_CAPACITY_CONFIRMATION_REQUIRED` | Different-day target would exceed capacity and `confirm_over_capacity` is `false`. Same payload as §7.9 |
| 409 | `CONFLICT` | Same `Idempotency-Key` replayed with a different payload, **or** the patient already holds a booking for the same attendee in the target session (§4.1) |
| 422 | `VALIDATION_FAILED` | Field errors, or a **4th** gap insertion between the same two neighbours (`details.reason: "gap_full"`) |
| 403 | `FORBIDDEN` | Another clinic's session, source or target |
| 404 | `NOT_FOUND` | No such session, appointment, or target session |

The first four are **business-rule failures, not validation typos** — branch on the code, and show the employee what the rule was rather than a field error.

#### Timed interruptions — not needed

A dedicated timed-interruption route is **unnecessary rather than deferred.** Scheduling Spec §14.2 computes an interruption's duration automatically as `resume − pause`, recorded on `session_adjustments`, so `pause`/`resume` (§7.4) already carry the behaviour.

Note that `pause`/`resume` do **not** stand in for postponement: pausing changes no appointment.

### 7.8 Start Today's Appointment Session

```
POST /api/v1/staff/sessions/{sessionVisit}/start
```

*(New in Spec v5 §7.6.)*

**Purpose.** Confirm that the doctor has arrived and examinations have actually begun.

**This exists because the clock is not evidence.** A session's planned start is a plan. Until a person confirms the doctor is seeing patients, telling patients otherwise is simply false — and a patient who travels to the clinic on that false signal has been actively misled. This endpoint is the only thing that makes `is_started` true.

**Access:** `auth:staff`, both roles, own clinic only. **Request body:** empty. **`Idempotency-Key` header:** recommended (see idempotency below — the transition is safe without it).

#### Preconditions

| # | Condition | On failure |
|---|---|---|
| 1 | Caller is active staff of the session's clinic | `403 FORBIDDEN` |
| 2 | Session status is `open` | `409 SESSION_NOT_ACTIVE` for `completed` / `cancelled` |
| 3 | **`now >= planned_start_at`** | `422 VALIDATION_FAILED`, message naming the planned start |

**Rule 3 is absolute.** A session cannot be started early, however ready the clinic is. If a doctor genuinely begins before the planned time, the planned start is wrong and belongs in the schedule template — not worked around here.

#### What it does, and what it does not

**Does:** records `actual_started_at`; freezes the accumulated pre-start delay into the session's delay (since Spec v9 (2026-10-05, `SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a) this frozen delay is a **start floor** for the first appointment, not a flat term added to every appointment); **auto-admits the first eligible waiting patient** (lowest internal ordering key among `booked`/`deferred`/legacy-`called`) as the session's current patient, if any exist — see [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md). *(New — this operational-model change; before it, Start changed no appointment's status.)*

**Does not:** assign any `queue_number`; change any `queue_number`; reorder anyone; re-key anyone; re-run any distribution. *(If you are looking for the queue run — it does not exist. See §7.3 rule 6.)*

> **Start still auto-admits. *(Note added 2026-10-05, v11.)*** Pressing Start admits the first eligible waiting patient, as above, and `can_start` keeps exactly its meaning. The alternative for an employee who already knows whom they want to see first is "Examine now" (§8.1a): on a session that has not started it answers `409 SESSION_ACTIVATION_REQUIRED` (`required_action: "start"`), and once confirmed with `confirm_session_activation: true` it starts the session — recording `actual_started_at` and freezing the pre-start delay exactly as this endpoint does — **without admitting anyone**, then examines the chosen patient. It is never offered before the planned start: that request answers `422`, as Start does, and rule 3 above stays absolute.

#### No actor is recorded

`actual_started_at` records **when**, never **who**. There is no `started_by_staff_id` in the request, the response, or the data model, and no audit trail is kept for this action (Spec §19, §20 F3). This is deliberate — do not add one, and do not display an attributed "started by".

#### Idempotency — safe to press twice

Starting a session is an **idempotent state transition in its own right**, independently of the `Idempotency-Key` mechanism:

- Calling it against an **already-started** session returns **`200` with the session's existing state**, including when **no `Idempotency-Key` was sent**. It is not an error and not a `409`.
- **`actual_started_at` is never rewritten.** The first successful call fixes it permanently.
- Two simultaneous requests result in exactly one write; the loser observes and returns the winner's value.

So a double-click, a retried request on a flaky connection, and two secretaries pressing at once are all safe. Supply an `Idempotency-Key` anyway where you can — §2's contract then applies additionally.

#### Response — `200`

Returns the **full session payload** of §7.1, not the trimmed shape `pause`/`resume` use. Starting changes several derived fields at once, and the client needs the refreshed session anyway, so there is one session shape across §7.1, §7.2 and here.

```json
{
  "success": true, "message": "تم بدء الجلسة.", "errors": null,
  "data": {
    "id": 812, "clinic_id": 45, "schedule_template_id": 7,
    "session_date": "2026-08-23", "start_time": "09:00", "end_time": "13:00",
    "status": "open", "is_past_planned_end": false,

    "planned_start_at": "2026-08-23T09:00:00+03:00",
    "actual_started_at": "2026-08-23T09:07:12+03:00",
    "is_started": true,
    "delay_minutes": 5,
    "can_start": false,

    "capacity": { "max_patients": 20, "booked_count": 14, "…": "…" }
  }
}
```

Note `delay_minutes: 5` for a `09:07` start, not `7`. The delay is frozen at the **last 5-minute floor step the patients were actually shown**, so no published Expected Time jumps at the instant of starting; the residual two minutes surfaces naturally as slip on the first consultation and is not double-counted.

#### Before the button is pressed

While `is_started` is `false` and the planned start has passed, `delay_minutes` climbs in 5-minute steps — `0` for the first four minutes, `5` from the fifth, `10` from the tenth. Show it on the dashboard: it is what patients are seeing.

**Amendment (2026-09-21, Scheduling Spec §12.2b Decision A):** before this date, each appointment's own `expected_time` (queue endpoints, not this session payload) stayed pinned at its nominal, undelayed schedule time throughout the pre-start wait, and the client was expected to separately combine it with this `delay_minutes` figure. That is no longer necessary — a not-yet-started session's per-appointment `expected_time` now already incorporates this same live, floored pre-start delay directly. `delay_minutes` here is still the authoritative session-level figure and nothing about this endpoint changed; only the *other* endpoints that expose `expected_time` now agree with it live, instead of only after Start. **(Superseded by Spec v9 (2026-10-05, `SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a).)** A not-yet-started session's per-appointment `expected_time` no longer incorporates the live pre-start delay as a flat term: the delay is a floor that moves only the appointments it overlaps, and a booking made while the session is late keeps the time it was promised. `delay_minutes` is unchanged.

**Bookings continue to be accepted throughout.** A late doctor blocks nothing — not patient booking, not staff additions, not the Daily window's own schedule (which still closes at the planned midpoint regardless, §7.1 of the Scheduling Spec).

#### Building the button

Drive the enabled state from **`can_start`**, not from your own clock arithmetic — the server owns the clinic's timezone and the session's real state.

| Server state | Button |
|---|---|
| `can_start: false`, `is_started: false`, before planned start | **Disabled**, showing the planned time. Do not hide it — staff need to see it exists and why it is unavailable |
| `can_start: true` | **Enabled**, primary emphasis, alongside "Doctor delayed by `delay_minutes` minutes" |
| Request in flight | Disabled with a spinner. The server is idempotent, but do not rely on that for double-submit |
| `is_started: true` | Replaced by "Session started at `actual_started_at`" |
| `422` returned | Inline error naming the planned start time |

### 7.9 Add an appointment

```
POST /api/v1/staff/sessions/{sessionVisit}/visits
```

*(New in Spec v5. Previously listed under "Deliberately absent". Implements user stories US-S14, US-S15, US-S16.)*

**Purpose.** Register a walk-in or a phone booking on a patient's behalf.

**Access:** `auth:staff`, both roles, own clinic only. **`Idempotency-Key` header: required.**

#### Request

| Field | Rules |
|---|---|
| `phone` | **required**. The patient's phone number — the identity key |
| `attendee_name` | **required**, max 255. Who the appointment is for |
| `requested_time` | nullable, `H:i`. A specific time, when the patient asked for one. Excludes `slot_key` |
| `slot_key` | nullable, integer ≥ 1. *(New in Spec v12.)* The `slot_key` of a place chosen from the list in §7.9a. A lookup into the places the server derives under its lock — never trusted. **Excludes `requested_time`** (`422` if both are sent) |
| `confirm_over_capacity` | boolean, default `false`. See the capacity flow below |
| `confirm_schedule_drift` | boolean, default `false`. See **Placement confirmation** below |
| `confirmed_placement_time` | nullable date. The `placement_time` the confirmation was shown for |
| `confirm_advance_quota` | boolean, default `false`. See **Placement confirmation** below |

#### Patient identity — reuse, never duplicate

The phone number resolves the patient:

- **Phone already known** → that existing patient is **reused**. A new patient record is *not* created. The name you entered is stored on the appointment as `attendee_name`; the patient's own registered name is **not** overwritten, so a secretary can never rename someone's account.
- **Phone unknown** → a new, unverified patient is created with the name you entered.

Either way the appointment is attached to the identity that phone represents, so when that patient later logs in, this appointment is already waiting for them.

#### Channel — a staff booking is *not* automatically Daily

`booking_channel` is determined by **when** the booking is created relative to the Daily window, exactly as it would be for a patient (Spec §7.7, invariant 3). Adding a patient before the Daily window opens creates an **`advance`** booking. Never infer the channel from the fact that staff created it, and never from the fact that it is a walk-in.

**Staff are not subject to the patient-facing Daily gate.** Patients cannot book Daily before the window opens; you can add a patient at any time — before the window opens, after it closes, and after the session has passed its planned end (Spec §7.4, §9).

#### Placement

Routed per Spec §8.3:

| You supplied | Route |
|---|---|
| No time | The first free slot at or after now. Uncapped |
| A `slot_key` from §7.9a *(Spec v12, route (c′))* | That place — its key and, for a numbered place, its number. Uncapped. Refused with `409 SLOT_NO_LONGER_AVAILABLE` if it is no longer one a booking may take. An extra appointment past the last position is confirmed first (`extra_appointment_on_duty`) |
| A time located where an **unclaimed position** lies (among the published appointments, Spec §8.3 — v10) | That position. Uncapped |
| A time located **between or inside appointments**, with no unclaimed position there (Spec §8.3 — v10) | A gap insertion. **Capped at 3** between the same two neighbours; a 4th returns `422` |

A gap insertion never renumbers the neighbours — that is the point of it — so the inserted patient has no number of their own and receives one when called. Its `queue_number` comes back `null`; show the approved copy, never a placeholder.

#### Over capacity — warn, then confirm

The booking is **never permanently refused** for being over capacity, and never silently accepted either.

**First request, `confirm_over_capacity: false`** → `409` with the figures needed to decide:

```json
{
  "success": false,
  "message": "سيتجاوز هذا الحجز السعة المخططة للجلسة.",
  "data": null,
  "errors": {
    "code": "OVER_CAPACITY_CONFIRMATION_REQUIRED",
    "capacity": {
      "max_patients": 10,
      "current":   { "active_booked_visits": 12, "over_capacity_count": 2 },
      "resulting": { "active_booked_visits": 13, "over_capacity_count": 3 }
    }
  }
}
```

`current` excludes the pending booking; `resulting` includes it. Both are computed live. Show the employee both, so no arithmetic is left to the interface, and require an explicit Confirm — **never auto-retry with `confirm_over_capacity: true`.**

**Retry with `confirm_over_capacity: true`** → the booking is created. The figures are **recomputed under a lock** at that moment; your earlier view is not trusted, so the final numbers may differ from the warning if the session changed in between. The resulting appointment is stamped `is_over_capacity: true` (§7.3).

> **Patients have no equivalent.** A patient booking that would exceed capacity is refused outright, with no confirmation path and no flag that unlocks one (Spec §18.4).

#### Response — `201`

```json
{
  "success": true, "message": "تمت إضافة الموعد.", "errors": null,
  "data": {
    "id": 9042, "session_visit_id": 812,
    "internal_queue_number": 15000, "queue_number": 15,
    "status": "booked", "booking_channel": "daily",
    "attendee_name": "أحمد علي", "is_over_capacity": false,
    "expected_time": "2026-08-23T12:30:00+03:00",
    "patient": { "id": 501, "full_name": "أحمد علي", "phone": "0912345678" },
    "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" }
  }
}
```

#### Placement confirmation (Spec §8.4a, §7.7)

A `requested_time` is kept **exactly** as typed and nothing is rounded to a slot start. *(Amended 2026-10-05, Scheduling Spec v10, §8.3: it is no longer mapped onto the planned grid.)* It is **located among the appointments as published** — the `expected_time` values on screen. Every appointment, and every vacated place, holds a window from its published start to its finish (half-open: a time exactly at a start is inside it, exactly at a finish is free time):

| The typed time falls… | Result |
|---|---|
| **inside a vacated place's window** | The booking takes that place (its key, and its number if it has one). A vacated gap-insertion place is staff-only and unnumbered; a patient or a postponed patient never takes it and is placed as below |
| **inside a live appointment's window** | The booking goes **right after it**, never in front of it (and after insertions already queued behind it, so two walk-ins typed for the same time keep their arrival order). The employee must confirm first: `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `placed_after_overlap` |
| **in free time between two appointments** (or before the first / after the last) | The booking goes between them **as typed, with no confirmation**; its initial `expected_time` is the typed time unless the next appointment starts before it ends, in which case that one moves later |
| **where an unclaimed position of the day lies between the two neighbours** | That position is claimed first (it has a number); only when there is none is the booking an insertion between the neighbours (capped at 3 per gap) |
| **outside the duty's positions** (at or after where they and everything queued on them run out) | The next available slot decides, with `moved_to_next_available` or `extra_appointment_on_duty` |

When the placement would **differ** from what was typed, nothing is created. The server answers `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED`:

    "errors": {
      "code": "SCHEDULE_DRIFT_CONFIRMATION_REQUIRED",
      "details": {
        "adjustments": ["placed_after_overlap"],
        "placement_time": "2026-10-04T09:40:00+03:00",
        "requested_time": "2026-10-04T09:33:00+03:00"
      }
    }

`message` is written for the employee, in clinic language, and states exactly what will happen. `adjustments` is one or more of:

| Value | Meaning |
|---|---|
| `moved_to_next_available` | The typed time is outside the duty's positions; the next available slot (at `placement_time`) will be used |
| `extra_appointment_on_duty` | Nothing is available; an extra appointment is added after the last one |
| `placed_after_overlap` | The typed time falls inside a live appointment (one still in the queue), so the booking goes right after it, at `placement_time` (the later of the typed time and the finish of the appointment ahead). Replaces `gap_collision_shift`, which no longer exists (Spec v10) |
| `outside_advance_window` | A staff **Advance** booking starts at or after the planned end of the duty |

Retry the same request with `confirm_schedule_drift: true` and `confirmed_placement_time` set to the `placement_time` you were shown. The server recomputes the placement under its lock and honours the confirmation **only** if it still lands at that time; otherwise it answers 409 again with the new outcome. (A client that sends the flag alone is still accepted.) The same payload and flags apply to a same-day postponement under `POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED`.

**Advance quota.** A staff booking classified `advance` when the Advance count has reached the quota answers `409 ADVANCE_QUOTA_CONFIRMATION_REQUIRED` with `errors.details.advance_quota` (`quota`, `advance_booked_now`, `advance_booked_after`, `daily_capacity_now`, `daily_capacity_after`). Retry with `confirm_advance_quota: true`. The booking stays `advance` and counts toward Daily Capacity `C − A`. Patients are refused instead.

**Start anchor.** A `requested_time` before the planned start of a duty that has not started, or at or before `actual_started_at` of one that has, is refused with `422 REQUESTED_TIME_BEFORE_SESSION_START`. A time already past is still `REQUESTED_TIME_IN_PAST`.

#### Errors

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `OVER_CAPACITY_CONFIRMATION_REQUIRED` | Would exceed capacity and `confirm_over_capacity` is `false` |
| 409 | `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` | The placement would differ from `requested_time` and `confirm_schedule_drift` is `false` or stale. `errors.details.adjustments` lists why |
| 409 | `ADVANCE_QUOTA_CONFIRMATION_REQUIRED` | A staff Advance booking past the Advance quota and `confirm_advance_quota` is `false` |
| 422 | `REQUESTED_TIME_BEFORE_SESSION_START` | `requested_time` is before the planned start (duty not started) or at or before `actual_started_at` (started) |
| 409 | `CONFLICT` | Duplicate booking for the same attendee in this session (Spec §4.1) |
| 409 | `SESSION_NOT_ACTIVE` | Session is completed or cancelled |
| 409 | `SLOT_NO_LONGER_AVAILABLE` | The place named by `slot_key` was taken, its time has passed, it is not offered to this booking, or it never was a place of this session. Nothing is created — re-fetch §7.9a and choose again |
| 409 | `CONFLICT` | Same `Idempotency-Key` replayed with a different payload (a different `slot_key` is a different payload) |
| 422 | `VALIDATION_FAILED` | Field errors, or a **4th** gap insertion between the same two neighbours |
| 403 | `FORBIDDEN` | Another clinic's session |

### 7.9a Available slots — the times an appointment can take

```
GET /api/v1/staff/sessions/{sessionVisit}/available-slots
GET /staff/api/sessions/{sessionVisit}/available-slots        (web mount, session cookie)
```

*(New in Scheduling Spec v12, 2026-10-06. Implements the secretary choosing a time instead of the server silently picking the first free place. Companion of §7.9; the mobile delta is `MOBILE_STAFF_AVAILABLE_SLOTS.md`.)*

**Purpose.** Tell the employee which times a new appointment could take right now, so they can choose one instead of leaving it to the server or typing a time blind.

**Access:** `auth:staff` (web: `auth:staff_web`), both roles, own clinic only — the same ability that lets the user add an appointment (§7.9). A patient token is `401`. Read-only; safe to call repeatedly. Web mount is throttled `api-read`.

#### What is offered

Three groups, merged, each place once, in queue order:

| Group | Meaning |
|---|---|
| **First empty slot** | The first position nobody has ever booked whose time has not passed |
| **Vacated places** | Every place still ahead left by a cancelled, no-show, postponed-away or out-of-turn-examined appointment (Spec §8.3.2) |
| **End of the queue** | The first place after the last one claimed — or the extra appointment staff may always add after it (Spec §8.3.1) |

Free positions in the middle of the day that are neither the first empty slot nor after the end are not listed; they stay reachable by typing their time.

Which places qualify is decided on the server, by the same rule the automatic placement uses: on a **future day** a booking that will be Advance is offered only the places an Advance booking may take; on **the current day every remaining place is offered** (the remaining places of the day are Daily places, Spec §6.1). The booking's own `booking_channel` is never changed by the list (§7.9).

#### Response — `200`

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "session_id": 812,
    "generated_at": "2026-10-06T09:20:00+03:00",
    "default_slot_key": 5000,
    "slots": [
      { "slot_key": 5000, "time": "2026-10-06T09:40:00+03:00" },
      { "slot_key": 7000, "time": "2026-10-06T10:00:00+03:00" },
      { "slot_key": 9000, "time": "2026-10-06T10:20:00+03:00" }
    ]
  }
}
```

| Field | Meaning |
|---|---|
| `slot_key` | The place's internal ordering key. Send it back as `slot_key` (§7.9). Opaque: never display it, never derive a time or an order from it |
| `time` | The Expected Time the appointment **would be published at** — the same cascade the queue is published by. An estimate that can only move later, never earlier |
| `default_slot_key` | The earliest entry. Preselect it. Always present and always one of `slots` |

There is **no label, reason, queue number or patient data** in an entry: the list is times only and does not explain why a time is on it. The queue number the patient receives is in the booking's `201` (`null` for an unnumbered insertion — the approved "assigned when called" wording).

#### It is a snapshot, not a reservation

Nothing is held for the employee. Another employee or a patient can take a listed place, and the clock can pass its time. The booking rechecks the chosen place **under the session lock** (§7.9): if it is gone the answer is `409 SLOT_NO_LONGER_AVAILABLE` and nothing is created. A listed `time` can also move later (never earlier) before the booking; the `201`'s `expected_time` is the truth.

#### Errors

| Status | `errors.code` | Condition |
|---|---|---|
| 401 | `UNAUTHENTICATED` | No or invalid token, or a patient token |
| 403 | `FORBIDDEN` | Another clinic's session |
| 404 | `NOT_FOUND` | Unknown session |
| 409 | `SESSION_NOT_ACTIVE` | The session takes no bookings — paused, completed or cancelled (the answer booking gives) |
| 422 | `VALIDATION_FAILED` | The session's date is in the past |

#### Client behaviour

Fetch the list when a session is shown, and again after a date change, after every booking, on `SLOT_NO_LONGER_AVAILABLE`, and when the screen regains focus (a stream that already exists may also refresh it on `visit.changed` / `session.queue_recalculated`; no new event was added). Preselect `default_slot_key`. Choosing a listed time and typing one are exclusive. Show times only.

---

## 8. Appointment Management

### 8.1 Update appointment status

```
PATCH /api/v1/staff/visits/{visit}/status
```

**Purpose.** Drives the queue as the clinic works through it, for every transition **other than** starting an examination — see §8.1a for that.

| Field | Validation |
|---|---|
| `status` | `required\|in:completed,no_show,deferred` |

`booked` cannot be re-set, and `cancelled` has its own endpoint (§8.2). Any other value, including `called` and `in_progress`, returns `422`.

> **There is no "call" step. (Changed — this operational-model change.)** Earlier revisions of this document described `called` as an intermediate status set by this endpoint, and `in_progress` as reachable from it. Neither is true any more:
> - `called` is **never produced** by any code path. It remains a valid *source* status only so a row already in it from before this change can still be examined, deferred, or marked a no-show — see the compatibility note in the new document [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md).
> - `in_progress` is reachable **only** through `POST /api/v1/staff/visits/{visit}/examine-now` (§8.1a), never through this endpoint. That endpoint enforces a rule this one cannot: at most one appointment per session may be `in_progress` at a time.
>
> `in_progress` **does** reach `no_show` directly through this endpoint ("Did not attend" on the current patient) — that is unchanged.

> **Completing the current patient auto-advances the queue. (New — this operational-model change.)** Setting `completed` on the current (`in_progress`) appointment does two things in one atomic operation: it completes that appointment, **and**, if another appointment is `booked`/`deferred`/(legacy)`called`, it automatically makes the one with the lowest internal ordering key (`internal_queue_number`) the new current patient (`in_progress`, `started_at` set) — no separate "Examine now" call needed for the ordinary case.
>
> `no_show` ("Did not attend") does **not** do this. It only frees the room: `current_patient` becomes `null` and nothing is auto-admitted. Staff choose who is next by calling §8.1a explicitly — a no-show is treated as needing a staff decision, an ordinary completion is not. See [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md) §3a for the full rationale.
>
> Auto-advance never changes any `queue_number` or internal ordering key, for the completed appointment or the one it admits. *(v11: the candidates are the waiting appointments only, lowest key first, so a patient who was examined out of turn is never one.)*

Timestamps are recorded automatically: `completed` sets `ended_at` (and, when it auto-admits another appointment, that appointment's `started_at`). `no_show` sets nothing new. (`called` and `in_progress` are not otherwise settable through this endpoint; see §8.1a for the explicit path.)

**A status change never changes any queue number** — neither this appointment's nor anyone else's. *(The one release of a number in the whole API is a patient's own, when they are examined out of turn through §8.1a — never through this endpoint.)*

#### `deferred` means *late* — turn passed, patient present and waiting

Scheduling Spec §10 defines `deferred` as the representation of a **late patient**: their turn has passed and they are waiting at the clinic. Setting it records lateness and nothing else.

A late patient:
- **Keeps their `queue_number`.** No renumbering, ever.
- Is **never** automatically moved to the end of the queue, automatically renumbered, or automatically marked `no_show`.
- Causes **no other patient to be pulled forward.**

Staff have exactly two actions for a late patient: cancel them (§8.2), or examine them now (§8.1a).

A patient who was **examined out of turn** cannot be set `deferred` at all *(New — v11)*: see "Refusal for a released place" after the error table below.

```json
{ "status": "completed" }
```

```json
{
  "success": true, "message": "تم تحديث حالة الموعد.", "errors": null,
  "data": {
    "visit": { "id": 9002, "internal_queue_number": 2000, "queue_number": 2, "status": "completed",
               "started_at": "2026-08-21T09:21:30+03:00", "ended_at": "2026-08-21T09:34:02+03:00" },
    "session": { "id": 812, "status": "open" }
  }
}
```

**A status change never changes any queue number**, neither this appointment's nor anyone else's.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | Value outside the allowed set |
| 409 | `INVALID_STATUS_TRANSITION` | Not reachable from the current status |
| 409 | `INVALID_STATUS_TRANSITION` | `status: deferred` for a patient whose place was released because they were examined out of turn. `errors.details.reason` is `"place_released"` *(New — v11)* |
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | Appointment in another clinic |

#### Refusal for a released place *(New — v11, 2026-10-05)*

A patient who was examined out of turn (§7.3 rule 9, §8.1a) released their place, which may already belong to someone else, so there is nowhere to send them back to wait. `PATCH status=deferred` on such a visit — the one in the room — is refused `409 INVALID_STATUS_TRANSITION` with `errors.details.reason` set to `"place_released"` (`details` also carries `current_status` and `requested_status`). It is **not** refused for a number-less patient who kept their place, such as an unnumbered insertion examined in turn. Once the visit is `completed`, no transition leaves it, so the ordinary `INVALID_STATUS_TRANSITION` (without `reason`) applies. "Did not attend" (`no_show`) and `completed` still work for the in-room patient. If the patient must wait again, add them as a new appointment.

```json
{
  "success": false,
  "message": "لا يمكن إعادة مريض عُوين قبل دوره إلى الانتظار، فقد أُفرغ موضعه.",
  "data": null,
  "errors": {
    "code": "INVALID_STATUS_TRANSITION",
    "details": { "current_status": "in_progress", "requested_status": "deferred", "reason": "place_released" }
  }
}
```

### 8.1a Examine now

```
POST /api/v1/staff/visits/{visit}/examine-now
```

*(Rewritten 2026-10-05 for Scheduling Spec v11. Earlier revisions described a status-only action that changed no number and no key, and that did not ask whether the session was running. Both are superseded below. The web dashboard reaches the same endpoint at `POST /staff/api/visits/{visit}/examine-now`, through the same controller and the same Service (`ExamineNowService`), so web and Flutter behave identically — every rule below is enforced on the server.)*

**Purpose.** Makes `{visit}` the session's **single current patient** and starts their examination, **in or out of turn**. This is the **explicit-choice** half of the replacement for the removed "call" step — the other half is automatic: completing the current patient (§8.1 `completed`) auto-admits the next one by internal order on its own. Use this endpoint whenever staff want someone **other** than that automatic choice (a specific patient, out of order), or to admit a patient when nothing is current. In **one transaction** it can also **start or resume the session** (without admitting anyone else), **end the current patient's consultation**, and — when the patient goes ahead of others who are still waiting — **release that patient's own place and number**. See [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](OPERATIONAL_MODEL_EXAMINE_NOW.md) for the removal of the "call" step and [`MOBILE_STAFF_API_SSE_CHANGES.md`](./MOBILE_STAFF_API_SSE_CHANGES.md) for the golden scenarios web and mobile are both tested against.

**Access:** `auth:staff`, both roles, own clinic (`VisitPolicy::examineNow`). When `confirm_session_activation` is `true` the caller must also be allowed to start **and** resume the session (`SessionVisitPolicy::start` and `::resume`) — the same clinic-scope check today, identical for both roles. Another clinic's appointment answers `403`/`404`, and **nothing is started or changed**.

**Reachable from the waiting statuses** — `booked`, `deferred`, or (legacy rows only) `called`. Not reachable from `in_progress` (it already is the current patient) or from any terminal status: `409 INVALID_STATUS_TRANSITION`. Offer the action on **every** waiting appointment.

#### Request

| Field | Validation | Meaning |
|---|---|---|
| `confirm_end_current` | `sometimes\|boolean` | Staff have seen who is in the room and confirmed ending that consultation. Absent or `false` while another appointment is `in_progress` → `409 CURRENT_PATIENT_EXISTS` |
| `confirm_session_activation` | `sometimes\|boolean` *(New — v11)* | Staff have seen that the session is not running and confirmed starting or resuming it. Absent or `false` while it is not running → `409 SESSION_ACTIVATION_REQUIRED`. A session that is already running ignores the flag |

Both are **confirmations the employee has granted**, never options: send neither on the first attempt, and add a flag only after the employee confirmed the dialog built from the matching `409` (see **Client behaviour**). A non-boolean value is `422`. The body may be empty.

#### What one request does, in order

All of it happens in **one transaction** that takes the **session's row lock first and the appointment's second** — the lock booking creation and Start also take, so no booking can claim a place while it is being released. A refused request changes nothing and publishes nothing.

1. **Eligibility of `{visit}`.** Not waiting → `409 INVALID_STATUS_TRANSITION`. This is judged before anything about the session, so a finished appointment is always refused as exactly that.
2. **Session state.** A session that is not running is answered with a confirmation or a refusal (next section).
3. **Another patient in the room.** → `409 CURRENT_PATIENT_EXISTS` unless `confirm_end_current` is `true`.
4. **Activate the session** — start or resume — if step 2 asked for it and it was confirmed, **without admitting anyone**.
5. **End the current patient**, if there is one: `completed` with `ended_at = now`, as §8.1 `completed` does, but without auto-admitting a successor — the patient named here is the one who goes in.
6. **Examine `{visit}`:** `in_progress`, `started_at = now`. If it goes ahead of anyone still waiting, **its place and number are released** (see **Out of turn**).

The confirmations are asked for in that order — visit, then session, then current patient — one `409` at a time, except for a paused session that still has a patient in the room, where a single `SESSION_ACTIVATION_REQUIRED` already names that patient.

#### Session state — a confirmation instead of a hint

| Session when called | Result |
|---|---|
| `open`, started | Proceeds |
| `open`, **not started**, planned start passed | `409 SESSION_ACTIVATION_REQUIRED`, `details.required_action: "start"` |
| `open`, not started, **before the planned start** | `422 VALIDATION_FAILED` with `details.planned_start_at` — the same refusal Start gives (§7.8, rule 3). Never offered for confirmation, and **not relaxed** by `confirm_session_activation` |
| `paused` (it had been started) | `409 SESSION_ACTIVATION_REQUIRED`, `details.required_action: "resume"` |
| `paused` and **never started** | `409 SESSION_NOT_ACTIVE` (`details.current_status: "paused"`, `details.attempted_action: "examine"`) — resume through the normal controls first (§7.4) |
| `completed` / `cancelled` | `409 SESSION_NOT_ACTIVE` (`details.current_status`, `details.attempted_action: "examine"`), whatever flags are sent |

With `confirm_session_activation: true`, the same request does the following in the same transaction:

- **Start** — records `actual_started_at` and freezes the pre-start delay at its last 5-minute step, exactly as §7.8 does (planned 09:00, now 09:20 → `accumulated_delay_seconds` 1200, so the session's `delay_minutes` reads 20). Start stays an explicit human action: it records **no actor**, it is **idempotent as a transition** (a session already running ignores the flag, and `actual_started_at` is never rewritten), and no flag starts a session before its planned start.
- **Resume** — back to `open`; the open pause is resolved and its interruption added to the session's delay **exactly once**, as §7.4 does (paused 09:10, resumed 09:20 → +600 s).
- **Neither admits anyone.** The plain Start endpoint (§7.8) and the plain Resume endpoint (§7.4) still **auto-admit** the first waiting patient, unchanged. Here the employee has already named who goes in.

`errors.details` of `SESSION_ACTIVATION_REQUIRED` (HTTP 409 — a confirmation, not a refusal):

| Field | Meaning |
|---|---|
| `required_action` | `"start"` or `"resume"` — what confirming will do |
| `planned_start_at` | ISO-8601 planned start of the session, in the clinic's timezone |
| `target_patient` | `{ "visit_id", "name" }` — the patient who will be examined |
| `current_patient` | `{ "visit_id", "name" }`, or `null`. Present when a **paused** session still has a patient in the room, so **one** dialog can say "resume the session, end X's consultation, start Y's" |

If only `confirm_session_activation` is sent while a patient is in the room, the answer is `409 CURRENT_PATIENT_EXISTS` and **everything is rolled back** — the session is left paused (or unstarted) — and the client then sends both flags. When the dialog was built from a `SESSION_ACTIVATION_REQUIRED` that carried a `current_patient`, send both flags at once.

#### Out of turn — what is released

**Out of turn** means that at least one other appointment still waiting (`booked`, `deferred` or legacy `called`) has a **smaller internal key** than `{visit}`. It is judged on the key alone — never on `queue_number`, never on Expected Time (Scheduling Spec §12.7).

| | In turn — nobody waiting sits ahead, including a late (`deferred`) patient who is first in line | Out of turn |
|---|---|---|
| The examined patient's `queue_number` and place | **Unchanged** — status only | **Released.** `queue_number` becomes `null`; the row keeps its key internally as the memory of the place, which becomes a vacated place |
| Everyone else's `queue_number` and key | Untouched | **Untouched** — nobody is renumbered, re-keyed or pulled forward |
| The patient it replaces in the room, if confirmed | `completed`; keeps their own number | `completed`; keeps their own number |
| The row itself | The same appointment | The **same appointment** — same `id`, same history, same SSE stream — which goes `in_progress` → `completed` like anyone else |

In turn, nothing changes for anyone: the examined patient keeps their number and place, and neither does any other number or key move. Out of turn, **the examined patient's own number and place are released and nobody else is touched.** A gap-insertion patient has no number, so only the place is released; a number-less patient examined **in turn** keeps their place.

What follows from a release is specified once, in §7.3 rule 9 (the place is a vacated place that the next booking may take; capacity is unchanged; the patient cannot be set back to `deferred`) and in §7.3 "Examined out of turn — the room-busy floor" (the waiting appointments the consultation overlaps are pushed later immediately; nothing moves earlier). The visible consequence for a client: after a `200`, other appointments' Expected Times may have moved later, so refresh §7.3 or apply `session.queue_recalculated`.

#### Responses

**In turn** — nobody waits ahead. Request body `{}` (S1 of the golden scenarios: p1 completed, p2 no-show, p3 pressed at 09:20):

```json
{
  "success": true, "message": "بدأت معاينة المريض.", "errors": null,
  "data": {
    "visit": { "id": 9003, "internal_queue_number": 3000, "queue_number": 3, "status": "in_progress",
               "started_at": "2026-08-21T09:20:14+03:00", "ended_at": null, "…": "…" },
    "session": { "id": 812, "status": "open" }
  }
}
```

**Out of turn** — released place, so the number, the key and the time are all `null` (S2: p3 and p4 wait ahead of p5). Request body `{}`; the whole appointment is shown so the nulls are unmistakable:

```json
{
  "success": true, "message": "بدأت معاينة المريض.", "errors": null,
  "data": {
    "visit": {
      "id": 9005,
      "internal_queue_number": null,
      "queue_number": null,
      "expected_time": null,
      "status": "in_progress",
      "patient": { "id": 734, "full_name": "هدى منصور", "phone": "+963955123456",
                   "gender": "female", "date_of_birth": null },
      "attendee_name": null,
      "booking_channel": "advance",
      "is_over_capacity": false,
      "booked_by_staff": null,
      "booked_at": "2026-08-16T10:22:41+03:00",
      "checked_in_at": null,
      "called_at": null,
      "started_at": "2026-08-21T09:20:14+03:00",
      "ended_at": null,
      "cancellation_reason": null,
      "updated_at": "2026-08-21T09:20:14+03:00"
    },
    "session": { "id": 812, "status": "open" }
  }
}
```

**Session not started** — `409`, request body `{}` (S6; planned 09:00, now 09:20). Nothing changed:

```json
{
  "success": false,
  "message": "لم تبدأ الجلسة بعد. تأكيد هذا الإجراء سيبدأ الجلسة ثم يبدأ معاينة المريض.",
  "data": null,
  "errors": {
    "code": "SESSION_ACTIVATION_REQUIRED",
    "details": {
      "required_action": "start",
      "planned_start_at": "2026-08-21T09:00:00+03:00",
      "target_patient": { "visit_id": 9005, "name": "هدى منصور" },
      "current_patient": null
    }
  }
}
```

After the employee confirms, resend with `{ "confirm_session_activation": true }` → `200`, same shape as above: the session is started (`actual_started_at` set, pre-start delay frozen), nobody was auto-admitted, and `{visit}` is `in_progress`.

**Session paused** — `409`, the *resume* variant, room free (`current_patient: null`):

```json
{
  "success": false,
  "message": "الاستقبال متوقف مؤقتاً. تأكيد هذا الإجراء سيستأنف الجلسة ثم يبدأ معاينة المريض.",
  "data": null,
  "errors": {
    "code": "SESSION_ACTIVATION_REQUIRED",
    "details": {
      "required_action": "resume",
      "planned_start_at": "2026-08-21T09:00:00+03:00",
      "target_patient": { "visit_id": 9005, "name": "هدى منصور" },
      "current_patient": null
    }
  }
}
```

**Paused, with a patient still in the room — one merged confirmation** (S8). `current_patient` is present, so one dialog covers resuming, ending that consultation and starting the target's:

```json
{
  "success": false,
  "message": "الاستقبال متوقف مؤقتاً. تأكيد هذا الإجراء سيستأنف الجلسة ثم يبدأ معاينة المريض.",
  "data": null,
  "errors": {
    "code": "SESSION_ACTIVATION_REQUIRED",
    "details": {
      "required_action": "resume",
      "planned_start_at": "2026-08-21T09:00:00+03:00",
      "target_patient": { "visit_id": 9003, "name": "سامر خليل" },
      "current_patient": { "visit_id": 9002, "name": "رنا العلي" }
    }
  }
}
```

Resend with **both** flags:

```json
{ "confirm_session_activation": true, "confirm_end_current": true }
```

→ `200`: the session is `open` again, the interruption was added to its delay once (paused 09:10, now 09:20 → +600 s), the patient who was in the room is `completed` with `ended_at`, and the target is `in_progress`.

**Another patient is in the room** — `409`, session running:

```json
{
  "success": false, "message": "يوجد مريض قيد الفحص حاليًا. تأكيد هذا الإجراء سينهي استشارته ويبدأ استشارة المريض الجديد.",
  "data": null,
  "errors": {
    "code": "CURRENT_PATIENT_EXISTS",
    "details": {
      "current_patient": { "visit_id": 9002, "name": "رنا العلي" },
      "target_patient": { "visit_id": 9003, "name": "سامر خليل" }
    }
  }
}
```

Resend with `{ "confirm_end_current": true }` → `200`: the current patient is `completed` and `{visit}` starts, atomically.

**Before the planned start** — `422`, with or without any flag (S7; planned 09:00, now 08:30). Nothing changes:

```json
{
  "success": false,
  "message": "لا يمكن بدء الجلسة قبل وقت البدء المخطط.",
  "data": null,
  "errors": { "code": "VALIDATION_FAILED", "details": { "planned_start_at": "2026-08-21T09:00:00+03:00" } }
}
```

#### Errors

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `SESSION_ACTIVATION_REQUIRED` | The session has not started (planned start passed) or is paused after having started, and `confirm_session_activation` was not sent. `details.required_action` is `start` or `resume`; a confirmation, not a refusal |
| 409 | `CURRENT_PATIENT_EXISTS` | Another appointment is already `in_progress` and `confirm_end_current` was not sent. Also the answer — with everything rolled back — when only `confirm_session_activation` was sent while a patient is in the room |
| 409 | `SESSION_NOT_ACTIVE` | The session is `completed` or `cancelled`, or `paused` and never started. `details.current_status` and `details.attempted_action: "examine"`; no flag changes the answer |
| 409 | `INVALID_STATUS_TRANSITION` | `{visit}` is not `booked`/`deferred`/`called` (`details.current_status`, `details.requested_status: "in_progress"`) |
| 422 | `VALIDATION_FAILED` | A flag is not a boolean, **or** the session has not reached its planned start (`details.planned_start_at`) |
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | Appointment in another clinic. Nothing is started or changed |

#### Realtime

After the commit, on the staff stream (`STAFF_SSE_DOCS.md` §7): `session.lifecycle_changed` (`started` or `resumed`) only when the request activated the session; `visit.changed` `status_changed` for the examined visit — with `queue_number: null` and `expected_time: null` when its place was released — and for the patient whose consultation was ended; and one `session.queue_recalculated` listing every appointment whose Expected Time moved, the examined visit excluded. A refused request publishes nothing.

#### Client behaviour

The web dashboard and the Flutter app must behave identically; the rules below are what the web does.

1. **Do not pre-gate the button on `is_started`** — nor on the session's `status` or `can_start`. Offer "Examine now" on **every waiting appointment**, call the endpoint, and answer its `409`s: the server knows whether the session is running and the client's copy may be stale.
2. **Build every dialog from `details`**, never from local state: `target_patient.name`, `current_patient.name` and `required_action` decide its title and body.
3. **Dialog flow.** First request: no flags. On `SESSION_ACTIVATION_REQUIRED`, show a dialog titled by `required_action` (start the session and examine X? / resume the session and examine X?) that names the target and, when present, the current patient; on confirm, resend with `confirm_session_activation: true` — **and** `confirm_end_current: true` when `current_patient` is not `null`. On `CURRENT_PATIENT_EXISTS`, show a dialog naming both patients; on confirm, resend with `confirm_end_current: true`, **keeping** any activation confirmation already granted.
4. **A paused session with a patient in the room is one dialog and one retry with both flags** — never the activation flag alone, which the server rolls back and answers with `CURRENT_PATIENT_EXISTS`.
5. **Never loop.** If the server asks again for something already confirmed in this exchange — the same code after its flag was sent — stop: surface the error, re-fetch the session and visits, and do not reopen the dialog or resend. Cancelling a dialog ends the exchange without any request.
6. **Other answers.** `422` with `details.planned_start_at` is **not** a confirmation: show an inline error naming the planned start. `SESSION_NOT_ACTIVE` means the day is closed, or the session is paused without ever having started: re-fetch and do not retry (for the paused case, point to the resume control, §7.4). `INVALID_STATUS_TRANSITION` means the appointment is no longer waiting: re-fetch.
7. **After a `200`**, use `data.visit` and `data.session`, and refresh the queue (or apply `session.queue_recalculated`). Render an examined-out-of-turn patient by §7.3 rule 5 — a dash, never the "assigned when called" wording.
8. **Never examine through `PATCH …/status`.** `in_progress` is rejected there with `422` (§8.1); this endpoint is the only way.

### 8.2 Cancel an appointment

```
POST /api/v1/staff/visits/{visit}/cancel
```

| Field | Validation |
|---|---|
| `cancellation_reason` | `nullable\|string\|max:255` |

The reason is **optional** *(changed 2026-10-06 — it was required)*. To cancel without one, omit the field or send `null`, an empty string or whitespace only: the appointment is cancelled exactly as it would be with a reason, and `cancellation_reason` is stored and returned as `null`. A reason that is sent must be a string of at most 255 characters. Patient cancellations were already optional, so both sides now behave alike. A client must not block its Cancel button on an empty text field, and must not send a placeholder such as `"-"` to satisfy the old rule — a placeholder would be stored and shown as if someone had written it.

Policy behaviour (§13, §14):

- **Before the appointment day** — the slot is freed and returns to advance availability.
- **On the appointment day** — advance capacity is **not** reopened. An operational gap is created, which staff may use for a patient physically present at the clinic.
- **No renumbering of anyone else.** The cancelled appointment becomes a record and its `queue_number` is `null` *(Spec v8 — previously it kept its number)*; every other patient's number is unchanged. The place still reserves one consultation duration, so nobody behind it advances. Cancellation takes the session row lock first.

```json
{ "cancellation_reason": "المريض اعتذر عن الحضور" }
```

```json
{
  "success": true, "message": "تم إلغاء الموعد.", "errors": null,
  "data": { "id": 9004, "internal_queue_number": 4000, "queue_number": null, "status": "cancelled",
            "cancellation_reason": "المريض اعتذر عن الحضور",
            "cancelled_on_appointment_day": true }
}
```

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `CANCELLATION_NOT_ALLOWED` | Already completed or cancelled |
| 422 | `VALIDATION_FAILED` | A reason that is not a string, or is longer than 255 characters. A missing or blank reason is **not** an error |

### 8.3 Correct visit identity

*(New in v7.5.)*

```
POST /api/v1/staff/visits/{visit}/correct-identity
```

**Purpose.** Clinic staff take no OTP step when booking, so a mistyped phone number is a known, recurring error. This endpoint fixes a mistyped phone (and, optionally, the attendee name) on **one specific appointment**, from the appointments/queue screen — it is **not** a general "edit patient" screen and has no entry point outside the context of a visit.

**Access:** `auth:staff`, both roles, own clinic only. Enforced by `VisitPolicy::correctIdentity()` — the same clinic-scope rule as `updateStatus()`/`cancel()`. **Patients can never reach this endpoint**, even for their own appointment: it can relink a visit onto a different patient's account, which is a staff-only decision.

#### Request

| Field | Validation |
|---|---|
| `phone` | `required\|string`, Syrian mobile format (`09XXXXXXXX`) |
| `attendee_name` | `nullable\|string\|max:255`. Same rule as booking (§7.9): this is the booking's own display name (`visits.attendee_name`) and never overwrites the patient's registered name |
| `confirm_relink` | `sometimes\|boolean`. See the confirmation flow below — **omit or `false` on the first attempt** |
| `clinic_id`, `clinic_patient_id`, `queue_number`, `sort_key`, `is_over_capacity` | **`prohibited`** |

#### What happens, depending on the phone

The corrected phone is looked up against every active patient (`patients` is unique on `(phone, is_active)`, so it resolves to at most one):

- **Matches nobody** (or matches the patient already on this visit) — the patient record already attached to `{visit}` is corrected in place. No relink, no notification. If the corrected number now collides with a *different* patient, that is not a validation error — it is Case B below.
- **Matches a different, existing active patient with prior history** — full patient-history merge is explicitly out of scope. Instead, only **this one visit** is relinked: its `clinic_patient_id` is repointed to that patient's own clinic-scoped record (created for this clinic if it does not already exist, same as an ordinary booking). The old, wrongly-linked patient record is left completely untouched — no deletion, no deactivation, no history change.

**Never touched by this endpoint, in either case:** `queue_number`, `internal_queue_number` (`sort_key`), `is_over_capacity`, `expected_time`, or any session capacity figure. This is an identity correction, not a new booking or a placement change — the response does not include a `session` block the way §8.1/§8.2 do, because nothing about the session changed.

#### Eligibility — only a visit staff might still act on

*(New in v7.6.)* A correction is refused with `409 IDENTITY_CORRECTION_NOT_ALLOWED` when `{visit}.status` is `completed`, `no_show`, `cancelled`, or `in_progress` — a final outcome has nothing left to correct, and correcting an identity mid-consultation has nothing left to serve either. It is refused the same way, regardless of the visit's own status, once the owning session has itself closed out (`session_visits.status` is `completed` or `cancelled`). Only `booked`, `called`, and `deferred` are eligible.

```json
{
  "success": false,
  "message": "لا يمكن تعديل بيانات موعد منتهٍ أو قيد الكشف حالياً.",
  "data": null,
  "errors": { "code": "IDENTITY_CORRECTION_NOT_ALLOWED", "details": { "visit_id": 9042, "status": "completed" } }
}
```

The session-closed variant carries `details.session_status` instead of `details.status`, with the message "لا يمكن تعديل بيانات موعد ضمن جلسة منتهية." Distinct from `VISIT_ALREADY_FINISHED` (postponement's own rejection, §7.7) — that code never blocks `in_progress` and speaks of postponing, not correcting.

> **The mobile client does not need to refresh queue state after this call.** Only the corrected visit's own patient display fields change. Re-fetch or patch that one row from the response below; there is no reason to re-fetch §7.3's full queue list on account of this action alone.

#### The confirmation flow — two calls, not one

A relink onto a different patient's account is **never applied on the first submit**, exactly like the over-capacity (§7.9) and postponement (§7.7) flows:

1. **First call**, `confirm_relink` omitted or `false`. If the corrected phone matches nobody (or the same patient), it succeeds immediately — see the Case A response below. If it matches a *different* existing patient, it is refused with `409 IDENTITY_RELINK_CONFIRMATION_REQUIRED`, carrying that patient's identity in `errors.details.existing_patient`.
2. **Show the confirmation dialog** to staff using `errors.details.existing_patient.name` / `.phone` — e.g. "This number belongs to *{name}*, who already has a record here. Link this appointment to them?"
3. **Second call**, same body, with `confirm_relink: true` added. This performs the relink. **Never auto-retry with `confirm_relink: true`** on the first attempt, and never send it without a fresh explicit staff decision each time a new match is shown.

If the matched patient already holds another active appointment in this same session, the second call is refused outright with `409 IDENTITY_RELINK_TARGET_ALREADY_BOOKED` — relinking anyway would leave two appointments under one identity in one session, which this feature does not attempt to reconcile. Staff must resolve that manually (e.g. cancel one of the two appointments) before retrying.

#### Response — `200`, Case A (phone corrected, no relink)

```json
{ "phone": "0922222222" }
```

```json
{
  "success": true, "message": "تم تصحيح بيانات المريض.", "errors": null,
  "data": {
    "visit": {
      "id": 9042,
      "internal_queue_number": 15000,
      "queue_number": 15,
      "expected_time": "2026-08-23T12:30:00+03:00",
      "status": "booked",
      "patient": { "id": 501, "full_name": "أحمد علي", "phone": "0922222222",
                   "gender": "male", "date_of_birth": null },
      "attendee_name": null,
      "booking_channel": "daily",
      "is_over_capacity": false,
      "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" },
      "booked_at": "2026-08-23T11:58:00+03:00",
      "checked_in_at": null, "called_at": null, "started_at": null, "ended_at": null,
      "cancellation_reason": null
    }
  }
}
```

`queue_number`, `internal_queue_number`, and `is_over_capacity` are identical to what they were before the call — compare against §7.3/§8.1's payload shape, which this response reuses byte-for-byte (`StaffVisitResource`).

#### Response — `409`, confirmation required (first attempt at Case B)

```json
{ "phone": "0933333333" }
```

```json
{
  "success": false,
  "message": "يوجد مريض آخر مسجل بهذا الرقم ولديه سجل سابق. هل تريد ربط هذا الموعد بحسابه؟",
  "data": null,
  "errors": {
    "code": "IDENTITY_RELINK_CONFIRMATION_REQUIRED",
    "details": {
      "existing_patient": { "id": 733, "name": "رنا العلي", "phone": "0933333333" }
    }
  }
}
```

Nothing changed on `{visit}` — it still points at whichever patient it did before this call.

#### Response — `200`, Case B (relinked, notification sent)

```json
{ "phone": "0933333333", "confirm_relink": true }
```

```json
{
  "success": true, "message": "تم تصحيح بيانات المريض.", "errors": null,
  "data": {
    "visit": {
      "id": 9042,
      "internal_queue_number": 15000,
      "queue_number": 15,
      "expected_time": "2026-08-23T12:30:00+03:00",
      "status": "booked",
      "patient": { "id": 733, "full_name": "رنا العلي", "phone": "0933333333",
                   "gender": "female", "date_of_birth": null },
      "attendee_name": null,
      "booking_channel": "daily",
      "is_over_capacity": false,
      "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" },
      "booked_at": "2026-08-23T11:58:00+03:00",
      "checked_in_at": null, "called_at": null, "started_at": null, "ended_at": null,
      "cancellation_reason": null
    }
  }
}
```

`internal_queue_number`, `queue_number`, `is_over_capacity`, and `expected_time` are byte-identical to Case A's response above — the relink changes only `patient` (and `attendee_name`, if it was also sent).

#### Response — `200`, Case B relinked, but no notification (no device token)

**Response shape is identical to the successful relink above** — a missing device token is never surfaced to the caller. Server-side, the patient the appointment is taken away from has the `identity_correction` notification queued exactly as usual; the queued job finds no registered device, records that outcome against the notification row (`no_token`), and returns without error. The relink itself never depends on, and never fails over, whether that patient has ever opened the app.

#### Response — `409`, target already booked in this session

```json
{ "phone": "0933333333", "confirm_relink": true }
```

```json
{
  "success": false,
  "message": "هذا المريض لديه بالفعل موعد فعّال في هذه الجلسة، ولا يمكن ربط موعد آخر بحسابه.",
  "data": null,
  "errors": {
    "code": "IDENTITY_RELINK_TARGET_ALREADY_BOOKED",
    "details": { "existing_patient_id": 733 }
  }
}
```

`{visit}` is unchanged — the relink is rejected outright, never partially applied.

#### Other responses

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `CONFLICT` | `attendee_name` was also sent and collides with another live appointment already booked under the *target* patient identity in this session (Spec §4.1) |
| 403 | `FORBIDDEN` | `{visit}` belongs to another clinic |
| 404 | `NOT_FOUND` | Unknown visit id |
| 422 | `VALIDATION_FAILED` | `phone` missing or not a valid Syrian mobile number; a prohibited field was sent |
| 409 | `IDENTITY_CORRECTION_NOT_ALLOWED` | `{visit}` is `completed`/`no_show`/`cancelled`/`in_progress`, or its session is `completed`/`cancelled` — see Eligibility above |
| 401 | `UNAUTHENTICATED` | Missing, expired, invalid, or revoked token |

#### The `identity_correction` push notification

A successful Case B relink dispatches exactly one FCM notification (`NotificationType::IdentityCorrection` / `notifications.purpose = "identity_correction"`), through the standard queued path (`NotificationDispatcher` → `SendFcmNotification` → `FcmChannel`) like every other notification in the catalogue.

- **Recipient:** the patient the appointment is taken **away from** — whoever, until this call, had a stranger's appointment sitting on their profile. **Never** the patient it is relinked *to*, who simply gains an appointment exactly as an ordinary booking would and needs no notice.
- **Payload is data-only**, like every FCM message this system sends (NOTIFICATION_SYSTEM_PLAN.md §5.1): it carries `type: "identity_correction"` and no other field — no patient name, no visit id, no clinic detail, no clinical information of any kind. The client renders its own generic, localized copy from the type alone (something to the effect of "an appointment was mistakenly linked to your profile and has been corrected").
- **Case A never sends this notification.** There is no other patient to tell — the same patient record simply had its phone corrected.
- A patient with no registered device token is not an error; it is recorded against the notification row as `no_token` and the relink itself has already succeeded regardless (see above).

#### Known gap — no realtime/SSE event

**This action does not currently publish anything to the staff SSE stream** (`STAFF_SSE_DOCS.md`) — `VisitChanged` is not dispatched. This is a deliberate scope decision for this endpoint, not an oversight to silently work around: nothing time-sensitive changed (`queue_number`, `internal_queue_number`, `expected_time`, and every capacity figure are all untouched), so there is nothing the existing `change_type` values (`booked`, `status_changed`, `cancelled`, `postponed`) correctly describe. If your client needs the open appointments list to reflect a correction **live**, without the staff member who made the change reloading their own screen, it must re-fetch that one visit or the session's list (§7.3) manually after a successful call. Flag this to the API maintainers if live propagation across devices turns out to matter in practice — extending the SSE contract is a separate, deliberate change, not something to route around client-side.

---

## 9. Clinic Patient Roster

### 9.1 List patients

```
GET /api/v1/staff/patients
```

Patients registered at **your clinic only**.

| Query parameter | Validation |
|---|---|
| `q` | `nullable\|string\|max:100` — name or phone |
| `status` | `nullable\|in:active,banned` |
| `page`, `per_page` | `min:1` / `between:1,50` |

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [
      { "id": 301, "patient": { "id": 501, "full_name": "سامر خليل", "phone": "+963991112233",
                                "gender": "male", "date_of_birth": "1988-04-12" },
        "status": "active", "first_visit_at": "2026-05-11T09:14:00+03:00",
        "visits_count": 7 }
    ],
    "pagination": { "current_page": 1, "per_page": 15, "total": 240, "last_page": 16, "has_more": true }
  }
}
```

`id` is the **clinic-patient record** id (use it in §9.2); `patient.id` is the global patient id.

> **`no_show_score` is not returned.** It is reserved for future development and entirely unused — no rule reads it, nothing writes it, and it must not appear in any API response (Scheduling Spec §19). It was published by an earlier draft of this document in error.

### 9.2 Patient detail

```
GET /api/v1/staff/patients/{clinicPatient}
```

Same object as one `items[]` entry, plus that patient's visit history **at your clinic only**.

| Status | `errors.code` | Condition |
|---|---|---|
| 404 | `NOT_FOUND` | Record belongs to another clinic |

### 9.3 Your own notification history

*(New in v7.2.)*

```
GET /api/v1/staff/notifications
```

**Access:** `auth:staff`, both roles. Scoped to the caller's own `clinic_staff_id` — a colleague's notifications are never returned, and neither are a patient's.

Read-only, paginated (`page`, `per_page`). There is **no read state anywhere in the schema**: `status` below is *delivery* status, not "read". There is no unread count and no mark-as-read endpoint, and a client must not present one.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [
      { "id": 4120, "purpose": "staff_capacity_reached", "label": "اكتملت السعة المخططة",
        "status": "sent", "visit_id": null,
        "sent_at": "2026-09-16T11:04:12+03:00",
        "requested_at": "2026-09-16T11:04:10+03:00" }
    ],
    "pagination": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1, "has_more": false }
  }
}
```

**No title or body text is persisted anywhere** (`NOTIFICATION_SYSTEM_PLAN.md` §5.1) — the dispatched FCM payload is data-only. `label` is presentation copy derived from `purpose`, the one piece of meaning the row carries. The four purposes that can appear here are the staff-facing ones (§2.2 S1–S4): `staff_patient_cancelled`, `staff_consultation_open`, `staff_session_not_started`, `staff_capacity_reached`.

`sent_at` is `null` while `status` is `pending` or `failed`; show `requested_at` in that case.

---

## 10. Endpoint Summary

| Method | URI | Roles |
|---|---|---|
| GET | `/api/v1/staff/me` | doctor, secretary |
| GET | `/api/v1/staff/clinics/{clinic}/settings` | doctor, secretary |
| PATCH | `/api/v1/staff/clinics/{clinic}/settings` | doctor, secretary |
| GET | `/api/v1/staff/schedule-templates` | doctor, secretary |
| POST | `/api/v1/staff/schedule-templates` | doctor, secretary |
| PATCH | `/api/v1/staff/schedule-templates/{scheduleTemplate}` | doctor, secretary |
| DELETE | `/api/v1/staff/schedule-templates/{scheduleTemplate}` | doctor, secretary |
| GET | `/api/v1/staff/sessions/by-date/{date}` | doctor, secretary |
| GET | `/api/v1/staff/sessions/{sessionVisit}` | doctor, secretary |
| GET | `/api/v1/staff/sessions/{sessionVisit}/visits` | doctor, secretary |
| **GET** | **`/api/v1/staff/sessions/{sessionVisit}/available-slots`** | **doctor, secretary — §7.9a, new in v12; web mount `GET /staff/api/sessions/{sessionVisit}/available-slots`** |
| **POST** | **`/api/v1/staff/sessions/{sessionVisit}/start`** | **doctor, secretary — §7.8, new in v5** |
| **POST** | **`/api/v1/staff/sessions/{sessionVisit}/visits`** | **doctor, secretary — §7.9, new in v5, `Idempotency-Key` required** |
| **POST** | **`/api/v1/staff/sessions/{sessionVisit}/postpone`** | **doctor, secretary — §7.7, new in v7, `Idempotency-Key` required** |
| POST | `/api/v1/staff/sessions/{sessionVisit}/pause` | doctor, secretary |
| POST | `/api/v1/staff/sessions/{sessionVisit}/resume` | doctor, secretary |
| POST | `/api/v1/staff/sessions/{sessionVisit}/cancel-day` | doctor, secretary |
| PATCH | `/api/v1/staff/visits/{visit}/status` | doctor, secretary |
| **POST** | **`/api/v1/staff/visits/{visit}/examine-now`** | **doctor, secretary — §8.1a; body `confirm_end_current`, `confirm_session_activation` (new in v11); web mount `POST /staff/api/visits/{visit}/examine-now`** |
| POST | `/api/v1/staff/visits/{visit}/cancel` | doctor, secretary |
| **POST** | **`/api/v1/staff/visits/{visit}/correct-identity`** | **doctor, secretary — §8.3, new in v7.5** |
| GET | `/api/v1/staff/patients` | doctor, secretary |
| GET | `/api/v1/staff/patients/{clinicPatient}` | doctor, secretary |
| GET | `/api/v1/staff/notifications` | doctor, secretary — §9.3, new in v7.2 |

### Deliberately absent

Every one of these returns `404`, and a test asserts the route does not exist.

| Absent endpoint | Why |
|---|---|
| `POST /api/v1/staff/sessions/{sessionVisit}/complete` | Removed. Completion is derived, never asserted — §7.5 |
| `GET /api/v1/staff/sessions` | Replaced by `GET /sessions/by-date/{date}` — §7.1 |
| `POST /api/v1/staff/visits` | Not offered. Add an appointment through its session: `POST /sessions/{sessionVisit}/visits` (§7.9). An appointment always belongs to exactly one session, and the session is never inferred |
| A dedicated timed-interruption route | Unnecessary rather than deferred — `pause`/`resume` carry it (§7.4, §7.7) |
| `DELETE /api/v1/staff/visits/{visit}` (and any delete of a clinic, doctor or specialization) | Deleting is a System Admin operation in the admin panel only (Spec §11b). Clinic staff **cancel** an appointment (§8.2), which keeps a vacated place; they never delete one |

> **No longer absent, as of v7:** `POST /sessions/{sessionVisit}/postpone` (§7.7) — contracted and implemented, both same-day and different-day.

> **No longer absent, as of Spec v5:** `POST /sessions/{sessionVisit}/visits` (secretary booking — §7.9), patient creation from the staff API (a staff booking creates an unverified patient for an unknown phone — §7.9), appointment date/time selection (§7.9 `requested_time`), the over-capacity override (§7.9 `confirm_over_capacity`), and queue allocation (assigned at booking creation — §7.3). Every dependency those entries cited has been resolved: the nullable `queue_number` state, the internal ordering key with its fixed 1000 gap, and the full idempotency contract with its persistence are all approved in Spec §5, §8.2, §17, and §20.

> **After an admin deletes things (Spec v14).** When a System Admin deletes a **clinic** (or its doctor), every token of that clinic's staff stops working — requests answer `401` — and the clinic's sessions and appointments are gone. When an admin deletes a single **appointment** of a live session, it disappears from the queue, nobody is renumbered, and the `expected_time` of the appointments behind it may be recomputed **earlier**; the change arrives as a `session.queue_recalculated` event like any other recomputation, so a client should simply apply the new values.

`SessionVisitPolicy::complete()` still denies unconditionally, so manual completion cannot be silently enabled by adding a route. **`SessionVisitPolicy::adjust()` is now an ordinary clinic-scope check** — postponement is contracted (§7.7) and implemented, and whether a *particular* postponement is legal is a domain rule the service enforces rather than an authorization question. **`VisitPolicy::create()` no longer denies unconditionally** — booking creation is a real capability, authorized by clinic scope.

---

## 11. Scheduling Rules — Approved, and What Remains Open

The scheduling rules are now approved in [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](SCHEDULING_ALGORITHM_SPECIFICATION.md). The blanket governance block previously imposed by Booking Policy §20 is **lifted** for everything that specification settles.

### Approved and no longer blocked

| Capability | Governing rule |
|---|---|
| Advance / Daily distribution and the fixed ratio | Spec §6 |
| Daily Capacity (`max_patients − advance booked at window-open`) | Spec §6.1 |
| Daily-window opening (clinic-configured) and closing (earliest of midpoint — by planned duration — staff stop, Daily Capacity) | Spec §7.1, §7.2 |
| **Queue numbers assigned at booking creation**, and the one remaining call-time case | Spec §5 |
| The general-case distribution accumulator, with a certified reference vector | Spec §6.3.1 |
| The placement map, stable across arrivals and reserving no capacity | Spec §6.3.2 |
| **Explicit session start, rejected before the planned start, idempotent as a transition, with no actor recorded** | Spec §7.6 |
| **Pre-start delay in 5-minute floor steps, frozen at Start** | Spec §12.3a |
| **Patient session selection and channel determination — including that staff bookings are never automatically Daily** | Spec §7.7 |
| Daily slot claims against the placement pattern, uncapped, bounded by Daily Capacity | Spec §8.4 |
| Staff-directed gap-based insertion, capped at 3 per gap, 4th request rejected | Spec §8.5 |
| Internal-key gap width, fixed at 1000, with no rebalance mechanism | Spec §8.2 |
| Staff manual additions at any time, including before the window opens and after it closes | Spec §9, §7.4 |
| Late-patient handling via `deferred` (staff-visible) / a safe patient-facing equivalent, and "consult this patient now" | Spec §10, §8.1 above |
| Cancellation and no-show behavior | Spec §11 |
| `expected_time`, delay accumulation, the never-earlier invariant, and the no-shared-Expected-Time rule | Spec §12, §12.7, §13 |
| Emergency and interruption handling, with interruption duration computed automatically as `resume − pause` | Spec §14 |
| Session continuation past the planned end, with no warning | Spec §15 |
| **`is_over_capacity` as an immutable creation-time snapshot, and `over_capacity_count` as a live derived value that is never stored** | Spec §18.2, §18.3 |
| **Staff warned-then-confirm over capacity; patients refused outright with no override** | Spec §18.4 |
| The full Idempotency-Key contract, including persistence | Spec §17 |
| **Secretary booking, session start, and postponement** — request, validation, responses, errors | §7.7, §7.8, §7.9 of this document |
| **Postponement** — same-day and different-day, single and group, the three rejections, explicit confirmation, no actor recorded | Spec §11a; contracted in §7.7 |
| **"Examine now" out of turn** *(v11, 2026-10-05)* — the examined patient releases their own place and number and nobody else's; the place becomes a vacated place; capacity unchanged; no way back to `deferred` | Spec v11 §10, §5, §8.3.2, §11; contracted in §8.1a and §7.3 rule 9 |
| **Room-busy floor** *(v11)* — an out-of-turn consultation delays the appointments it overlaps, immediately and never earlier; supersedes §12.5's "counted once, through the next completion" for a recorded appointment | Spec v11 §12.2a, §12.5, §12.6, §14.1; §7.3 |
| **Session activation by confirmation** *(v11)* — "Examine now" may start or resume the session without admitting anyone; pause/resume control on the web home page | Spec v11 §7.6, §14.2; §8.1a, §7.4 |

### Removed in Spec v5 — do not implement

| Removed | Replacement |
|---|---|
| **The queue run.** Formerly "triggered by session start, independent of the Daily window's state" (old Spec §7.3) | Numbers are assigned at booking creation (§7.3, §7.9). Session start assigns and changes nothing |
| **Queue-run execution mode** — scheduled primary, lazy fallback (old Spec §7.5) | No scheduled process exists. **No scheduler may start a session, assign a number, or advance an appointment's status** |
| **The session-level `is_over_capacity` field** | `capacity.over_capacity_count`, derived live (§7.1) |
| Any stored `over_capacity_count` | Derived on read. Never a database column (Spec §20 F1) |
| `started_by_staff_id`, or any actor attribution on session start | Nothing. No audit trail is kept for the Start action (Spec §20 F3) |

### Still UNRESOLVED — do not implement

**Nothing in the Scheduling Algorithm Specification remains UNRESOLVED (§20.4).**

The one contradiction found during implementation — §11a.1 moving a booking's position against §12.4 deriving `expected_time` from ordinal rank — **was resolved in Spec v6.2** by withdrawing v6's same-day `queue_number` exception. No position moves in either case; the appointment is cancelled in place and a second row takes the new position, so the never-earlier rule holds structurally and no storage was added. See §7.7. *(Spec v8: the vacated row now gives up its `queue_number` and keeps only its key; the same-day-new-number rule is retained as an explicit choice.)*

The items previously listed here remain approved:

- **Postponement** — approved in Spec §11a (amended v6.2), **contracted in §7.7 above, and implemented in full** — same day and different day.
- **Over-capacity warning history** — approved in Spec §18.5: it is **not stored**. `is_over_capacity` and the derived `over_capacity_count` remain the only record, and no warnings table exists or may be added.

One configuration question remains open and blocks nothing: whether `daily_booking_closes_minutes_before` is repurposed or retired (§5.1). It is not a scheduling rule.

*(The two items listed here in v2–v4 — the general-case accumulator and the internal-key gap width — were approved in Spec §6.3.1 and §8.2 and have been removed. They were stale. The persistence note that followed them is also removed: Spec §20 now specifies all of it.)*

### Endpoint status

**Booking creation, the over-capacity override, walk-in insertion, gap filling, session start, and postponement are all documented** (§7.7, §7.8, §7.9). **Every staff capability now has a written contract, and every one of them is implemented.** The data model supporting the nullable queue-number state, the internal ordering key, and idempotency-key storage is specified in Spec §20; postponement adds nothing to it.

**For client developers:** the rules above are stable and safe to design against. In particular, build on the guarantees that an assigned `queue_number` never changes, that `expected_time` never moves earlier, and that **`is_started` — never the clock — is the only signal that examinations have begun.**

---

## 13. Real-Time Updates (SSE)

Clinic staff can receive live updates for their clinic's queue — bookings, status changes made
by patients or other staff, session lifecycle actions, and Expected Time recalculation —
without polling, over Server-Sent Events. This is documented as its own contract, separate from
this REST document, in [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md). REST remains the source of
truth; the SSE stream is a notification channel only.

---

## 14. Change Log

| Version | Date | Change |
|---|---|---|
| **v12.1** | **2026-10-06** | **Staff cancellation reason is optional (§8.2).** `POST /visits/{visit}/cancel` — `cancellation_reason` changes from `required` to `nullable` (omitted, `null`, empty and whitespace-only all cancel without a reason and return `cancellation_reason: null`); a reason that is sent is still validated (string, ≤ 255). Strictly a relaxation: a client that always sends a reason is unaffected, and no status code, error code, response field, event or authorization rule changed. **Web:** the home page's pause / resume control was removed (§7.4); `POST …/pause` and `…/resume` are unchanged. See [`MOBILE_STAFF_CANCELLATION_REASON.md`](./MOBILE_STAFF_CANCELLATION_REASON.md). |
| **v12** | **2026-10-06** | **Choosing from available slots (Scheduling Spec v12, §8.4 route (c′)).** New read endpoint `GET /sessions/{sessionVisit}/available-slots` (§7.9a): the first empty slot, every vacated place still ahead and the end of the queue, as times only (`slot_key` + `time`, plus `default_slot_key`) — on a future day judged by the booking's channel, on the current day every remaining place. **Request:** `POST /sessions/{sessionVisit}/visits` gains the optional `slot_key` (§7.9), exclusive with `requested_time`. **Errors:** new `409 SLOT_NO_LONGER_AVAILABLE`. A chosen extra appointment keeps its `extra_appointment_on_duty` confirmation. Additive and non-breaking: omitting both fields, or sending `requested_time`, behaves exactly as before. No migration; no new event. Mobile delta: `MOBILE_STAFF_AVAILABLE_SLOTS.md`. |
| **v11** | **2026-10-05** | **"Examine now" out of turn, session activation by confirmation, and the room-busy floor (Scheduling Spec v11).** `POST /visits/{visit}/examine-now` is now implemented by `ExamineNowService` and §8.1a is rewritten. **Request:** new optional boolean `confirm_session_activation` beside `confirm_end_current`. **Errors:** new code `SESSION_ACTIVATION_REQUIRED` (409, a confirmation: `details.required_action` `start`\|`resume`, `planned_start_at`, `target_patient`, `current_patient`); `422 VALIDATION_FAILED` (`details.planned_start_at`) before the planned start, never relaxed by the flag; `409 SESSION_NOT_ACTIVE` with `attempted_action: "examine"` for a closed day or a session paused before it ever started; the check order is visit eligibility, then session state, then current patient. Confirming starts or resumes the session **without auto-admitting** anyone (plain Start and Resume still auto-admit); a paused session with a patient in the room is answered with **one** merged confirmation and both flags are sent together. **Out of turn** (another waiting appointment has a smaller internal key): the examined patient **releases their own place and number** — `queue_number`, `internal_queue_number` and `expected_time` are `null` on the row, for life — while the place becomes a vacated place the next booking may take; nobody else is renumbered, re-keyed or pulled forward; capacity is unchanged; `PATCH status=deferred` for that patient is `409 INVALID_STATUS_TRANSITION` with `details.reason: "place_released"`. In turn, nothing changes. **`GET /sessions/{id}/visits`** (§7.3): released rows are listed after everyone who has a position and report `internal_queue_number: null` — clients must sort nulls last and never assume it is present; rules 2, 3, 4, 5 and 8 amended and new rule 9. **Expected Time:** a consultation outside the queue occupies the room but no place and is reflected immediately through a derived, never-stored floor, superseding §12.5's "counted once, through the next completion" for a recorded appointment (an unrecorded emergency is unchanged); reference case in §7.3. §7.4 documents the **web home page's pause/resume control** (pause confirmed because it blocks all bookings; resume auto-admits); §7.8 notes that Start still auto-admits. §2 lists `SESSION_ACTIVATION_REQUIRED` and `CURRENT_PATIENT_EXISTS`; §10 lists the examine-now route, which the summary had omitted; §11 records the approved rules. **Additive:** the request field and the error code. **Behaviour changes old clients may mishandle:** null `queue_number`/`internal_queue_number`/`expected_time` on an in-room or completed patient, a `409` that must open a dialog, and a button that must not be pre-disabled. **Deploy:** migration `2026_10_05_000002_add_place_released_at_to_visits_table` (nullable `visits.place_released_at`, a generated column `holds_place`, and the unique index `v_sv_sk_uq` re-scoped to it); no data migration, existing appointments untouched; its `down()` cannot run once a released place has a new occupant. Golden scenarios S1–S10 are in `MOBILE_STAFF_API_SSE_CHANGES.md`. |
| **v10** | **2026-10-05** | **Typed times are located among the published appointments (Scheduling Spec v10, §8.3).** A `requested_time` is no longer mapped onto the planned grid; it is located among the appointments **as published** (the `expected_time` values on screen). Inside a vacated place's window the booking takes that place; inside a live appointment's window it goes right after it, after a `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` confirmation; in free time between two appointments it goes between them as typed, with no confirmation; an unclaimed position between the neighbours is claimed before an insertion is made (3-per-gap cap unchanged). **`adjustments[]`: `gap_collision_shift` is removed and `placed_after_overlap` is added** — the values are now `moved_to_next_available`, `extra_appointment_on_duty`, `placed_after_overlap`, `outside_advance_window`. Same-day postponement uses the same placement. Fixes a case where a time that looked free on screen (typed 03:30) was published at 03:50. No schema change; existing appointments are untouched. |
| **v9** | **2026-10-05** | **Promised times and the start floor (Scheduling Spec v9, §12.3a).** `expected_time` no longer slides with the live pre-start delay: the start delay is a floor (virtual predecessor) rather than a flat term, only interruptions stay flat, and a no-time booking made while the session is late keeps its promised time (`slot nominal + delay`, stored as `requested_slot_time`). **No endpoint, request, response field or error code changed**; `delay_minutes`, the banner and notifications report the same totals. No data migration: appointments already stored are shown from their slot time under the new rules, so some may read earlier than before in a session already running late at deployment (accepted by the product owner). |
| **v8** | **2026-10-05** | **Vacated places (Scheduling Spec v8, §8.3.2).** A cancelled, no-show or postponed-away appointment is now a record only: `queue_number` is `null` for it in every response (additive — clients already tolerate `null`), and the number goes to the place's next occupant. §7.3 rules 3 and 5, the cancel endpoint (§8.2: `queue_number: null`; `internal_queue_number` is the visit's `sort_key`, the internal ordering key, not the number), and §7.7 (postponement keeps the key only; always a new number; the vacated place keeps reserving its time and is reused only by a later booking) are updated. No other patient is renumbered and no `expected_time` moves earlier because of a vacated place. |
| **v7.6** | **2026-10-03** | **Typed times are honoured exactly, and every adjustment is confirmed (Scheduling Spec v7.5, §8.4a).** `requested_time` is mapped onto the delay-adjusted timeline and kept as typed *(superseded in part by v10: it is now located among the published appointments, and `gap_collision_shift` is replaced by `placed_after_overlap`)*. `SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` now covers every placement that would differ from the request (`adjustments[]`, `placement_time`) and `confirm_schedule_drift` is bound to the outcome shown via `confirmed_placement_time`; `POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` gains the same fields. New `ADVANCE_QUOTA_CONFIRMATION_REQUIRED` / `confirm_advance_quota` for a staff Advance booking past the quota, new `422 REQUESTED_TIME_BEFORE_SESSION_START`, and a staff Advance booking past the planned end is confirmed first. Additive: existing fields and codes are unchanged. |
| **v7.5** | **2026-09-25** | **New §8.3, `POST /visits/{visit}/correct-identity`.** Clinic staff take no OTP step at booking, so a mistyped phone is a known, recurring error; this endpoint corrects one, scoped to a single appointment from the appointments/queue screen — it is not a general patient-edit screen. Two outcomes: the corrected phone matches nobody (or the patient already on the visit), so that patient record is simply corrected in place; or it matches a **different**, existing active patient with prior history, in which case only this one visit is relinked to that patient's own record — never a merge of histories, and never applied without an explicit second call carrying `confirm_relink: true` (same shape as the over-capacity and postponement confirmation flows in §7.7/§7.9). A relink is refused outright with the new `IDENTITY_RELINK_TARGET_ALREADY_BOOKED` if the matched patient already holds another active appointment in this session. Two new error codes added to §2's table: `IDENTITY_RELINK_CONFIRMATION_REQUIRED` and `IDENTITY_RELINK_TARGET_ALREADY_BOOKED` (both 409). **Never touches** `queue_number`, `internal_queue_number`, `expected_time`, or any capacity figure — clients do not need to refresh queue state on account of this call alone. A successful relink queues one data-only `identity_correction` FCM notification to the patient the appointment is taken **away from** (never the one it is relinked to); a missing device token is recorded against the notification row and never fails the relink. **Known gap, called out explicitly:** this action does not publish a `VisitChanged` SSE event, so a correction is not currently visible live on another staff device without a manual re-fetch. |
| **v7.4** | **2026-09-24** | **Weekly template edits now cascade to strictly future generated sessions only.** This reverses the specific v6.2 statement that "editing a template afterwards does not reach a day already generated," replacing it with the Scheduling Spec 2026-09-24 amendment: a `PATCH /schedule-templates/{scheduleTemplate}` propagates `start_time`, `end_time`, `max_patients`, `advance_booking_quota`, and `consultation_duration_minutes` to matching sessions by clinic, weekday, and template slot identity only when the session date is later than today in the clinic's timezone. Today's session and all past sessions are explicitly excluded, not merely unaffected in practice. Existing appointment `is_over_capacity` snapshots remain immutable. Appointments still fitting inside the updated future session window receive recalculated Expected Time automatically; appointments whose original slot no longer exists go through the existing postponement mechanism. The save has no review/confirm gate; it returns a non-blocking `schedule_template_cascade` summary in `data` for staff clients to display after the fact. |
| **v7.3** | **2026-09-20** | **§7.5 reversed for one direction: session completion now also waits for the planned end.** Previously documented in emphasized prose as "Not the clock... completes immediately, even hours before its scheduled end" — that half is withdrawn by explicit product-owner decision (Scheduling Spec §15, amended). Completion now requires a **fourth** condition alongside the existing three: `now >= session.end_time`. The other direction is unchanged — a session with outstanding work still never auto-closes, refuses a booking, or warns for running past its planned end. **Two triggers, not one:** the existing appointment-triggered re-check (inside the same transaction as the triggering write) still suffices whenever the planned end has already passed by the time the last appointment turns terminal; a new periodic sweep, `sessions:complete-finished` (every minute, `open` sessions only — **not** `paused`), covers the case where every appointment is already terminal before the planned end arrives, since nothing appointment-shaped is left to re-trigger the check once the clock catches up. Both triggers evaluate the identical four-condition derivation; the sweep is a no-op for anything not genuinely eligible. A walk-in added while a session is "waiting on the clock" reopens condition 3 ("no appointment is in a non-terminal state") immediately, exactly as at any other time — nothing about this state is cached. No new endpoint, payload, or error code. No migration — `session.end_time` already exists. |
| **v7.2 draft** | **2026-09-16** | **A fixed opening time for the Daily window, and a staff notification history.** §5.1/§5.2 gain `daily_booking_opens_at` and `daily_booking_opens_days_before`: the employee may now state when the Daily window opens as a **wall-clock time identical on every working day** (`0` = that morning, `1` = the evening before), which `daily_booking_opens_minutes_before` could not express — being relative to each session's planned start, one stored offset lands at a different clock time on a day that starts later. **The clock time is the authority when set**; `null` hands control back to the offset, so **every existing clinic's window is unchanged and nothing was backfilled**. One additive, reversible migration on `clinics`; `daily_booking_opens_minutes_before` keeps its name, meaning and validation, and `daily_booking_closes_minutes_before` is untouched — it still governs nothing (§7.2) and its fate is still the one open configuration question in §5.1. New **§9.3 `GET /notifications`** — the caller's own notification history, scoped by `clinic_staff_id`, read-only, with labels derived from `purpose`; the four staff purposes gain Arabic labels in `NotificationResource`, where previously they fell through as raw enum strings. **No read state was added**: the schema has none, so there is no unread count and no mark-as-read, and clients must not present one. No existing endpoint, payload or error code changed. Added alongside the clinic-staff Blade portal (`/staff/*`), which consumes exactly these endpoints through a session-authenticated re-mount rather than a parallel implementation — see `ARCHITECTURE.md`. |
| **v7 draft** | **2026-09-09** | **§7.7 is now a contract rather than a rule summary.** `POST /sessions/{sessionVisit}/postpone` is specified end to end: **one route** carrying a `mode: single\|group` discriminator, with the presence of `target_session_id` distinguishing a same-day move from a different-day one — four combinations, tabulated explicitly. A same-day single move takes `target_time`; a same-day group takes `from_time`, an optional `to_time` (null meaning "to the end of the session") and one `shift_minutes` offset. **A different-day postponement cancels the source appointment and creates a new one in the target**, for both single and group, because the target's capacity, channel, and placement rules must be evaluated as for any other booking and because `is_over_capacity` is an immutable creation-time snapshot that could not travel with a moved row; the response therefore reports both `source_visit_id` and the new `visit_id`. Placement reuses §7.3's routes unchanged — an uncapped slot claim, or a gap insertion **capped at 3** between the same two neighbours — and a gap insertion returns `position` and `queue_number` as `null`, as it does for booking. **No other patient is renumbered or re-keyed.** The confirmation exchange mirrors §7.9: an unconfirmed request returns `409 POSTPONE_CONFIRMATION_REQUIRED` carrying each affected appointment's `expected_time` as `from`/`to`, and `confirm: true` applies it with placement and capacity recomputed under a row lock. A different-day move can require **two** separate confirmations — `confirm` for the postponement and `confirm_over_capacity` for the target's capacity — deliberately not merged, since one flag accepting both would make the capacity decision implicit. **Three new error codes** added to §2's central table: `POSTPONE_CONFIRMATION_REQUIRED`, `POSTPONE_WOULD_MOVE_EARLIER`, and `VISIT_ALREADY_FINISHED` (all 409); the third §11a rejection reuses the existing `SESSION_NOT_ACTIVE` with `details.attempted_action: "postpone"`. `OVER_CAPACITY_CONFIRMATION_REQUIRED`, previously defined only inside §7.9, is added to that table too. The operation is **all or nothing** — a group in which any member fails applies to nobody — and **no actor is recorded**. §7.6's stale claim that postponement "requires the delay-propagation rules of Spec §12 and the internal ordering key of §8.2, neither of which is implementable yet" is corrected: both were approved in Spec v5–v6. §10 moves the route from "Deliberately absent" to the summary table, §11 records postponement as approved **and** contracted, and the note that `SessionVisitPolicy::adjust()` denies unconditionally is rewritten. **Requires no migration**: `session_adjustments` already carries `postpone_selected` (written for `mode: single`) and `postpone_day` (for `mode: group`), and `adjustment_affected_visits` already carries `new_queue_number` and `new_session_visit_id`. **Implemented in the same revision, for the different-day case only.** Implementation surfaced a contradiction between Spec §11a.1 (a same-day postponement moves a booking's position) and §12.4 (Expected Time is derived from ordinal rank, and §12.6 holds structurally *only* while positions never move) — moving one appointment later pulls everyone between its old and new position earlier, which §11a.4 prohibits, and the fix §12.4 names is storage §20.2 F5 forbids. The same-day shapes therefore return `501 SCHEDULING_RULE_NOT_SPECIFIED`; §7.7 and §11 record the open decision. The different-day path moves no position — it cancels the source, which keeps its internal key so nobody advances, and creates a new appointment in the target through the ordinary booking path. No existing endpoint, payload, or error code changed. |
| **v7.1 draft** | **2026-09-12** | **Same-day postponement implemented; one numbering rule for both cases (§7.7).** v7 shipped the different-day path and returned `501` for the same-day one, because Spec §11a.1 (a same-day move keeps `queue_number`) could not be reconciled with §12.4 (Expected Time comes from ordinal rank, and the never-earlier rule holds only while positions never move). **Spec v6.2 resolves it** by withdrawing the same-day exception. Both cases now work identically: the original appointment is **cancelled in place**, keeping its internal key **and** its own number so its slot stays reserved and nobody behind it advances, and a second appointment takes the new position with a **new** `queue_number`. `SCHEDULING_RULE_NOT_SPECIFIED` is removed from §7.7's error table. **What the two paths preserve differs and is now documented:** a same-day move carries `booking_channel` and `is_over_capacity` across untouched and re-checks no capacity — the patient is already counted in the session — while a different-day move is a genuine new booking subject to the target's capacity, channel and placement rules (Spec §11a.2b). §7.7 also records that the vacated slot is a reserved gap which staff may fill deliberately, via "Consult this patient now" (§8.1) or by adding a patient at that time, the latter landing as a gap insertion that pushes later appointments **later** — ordinary, allowed, and identical to what already follows any cancellation. One migration, and it fixes a separate defect: `v_sv_cp_an_uq` counted cancelled rows, so a patient who cancelled and re-booked in the same session got a unique-constraint violation where the service had already allowed the booking. A second generated column now scopes that one index; **`is_active` is deliberately untouched**, because `v_sv_qn_uq` and `v_sv_sk_uq` depend on it to keep a cancelled row reserving its number and its key. No other endpoint, payload, or error code changed. |
| **v6.2 draft** | **2026-08-26** | **Sessions are materialized on demand; `GET /sessions/by-date/{date}` no longer 404s for a scheduled day.** A `SessionVisit` is generated from its weekly template the first time the concrete day is needed, and nothing pre-generates a calendar — so a normal future working day previously had no row, no id, and therefore no way to open it or add a walk-in (§7.9 takes the id in its path). §7.1 now **creates the session when the templates cover that date** and returns `200` with a real id; `404` means the weekday is not scheduled, never merely that nobody opened the day before. Every sitting on the date is generated, not only the earliest, since nothing else would ever reach a second sitting. Generation snapshots `max_patients`, `advance_booking_quota` and the consultation duration, and an existing session is returned **untouched** — repeat calls create nothing and rewrite no snapshot, so a template edit still never reaches an already-generated day (§6). **Past dates are never generated**, since a templated past date with no row is a day that never ran. Natural key `(clinic_id, session_date, start_time)`, already enforced by the `sv_csac_uq` unique index — no migration. No endpoint, request shape or error code changed. |
| **v6.1 draft** | **2026-08-26** | **API surface wired to the implemented scheduling rules; no rule changed.** §8.1's `ordering` is now `internal_queue_number_asc` in fact as well as in this document — the queue is sorted by `visits.sort_key`, the internal ordering key (Spec §8.2), where it was previously sorted by `queue_number`. **`internal_queue_number` now carries the real key**, so its values run in steps of 1000 (`1000, 1500, 2000`) rather than the small integers the earlier examples showed; §8.1 rule 3 gains an explicit note that it is a sort value and never a display value, and `queue_number` is the number to show. **`expected_time` is a real value on every appointment** rather than `null`, derived per Spec §12 from the planned start, the appointment's rank and the session's accumulated delay, and `null` only for a `completed`, `cancelled` or `no_show` appointment, which has nothing expected of it. **`queue_number` is likewise real** rather than `null`. Examples updated throughout. No endpoint, request shape or error code changed. |
| **v6 draft** | **2026-08-25** | **Aligned to Scheduling Spec v6 — both remaining open items closed.** **§7.7 rewritten from "Postponement and timed interruptions — deferred" to "Postponement — specified."** The rule is approved in Spec §11a: same-day or different-day; the postponed patient gets a new internal ordering key routed through the existing gap-insertion (3-per-gap capped) and slot-claim (uncapped) mechanisms; **`queue_number` unchanged for same-day**, reassigned by the target session's rules for different-day; **no other patient is renumbered**; group postponement by time range either shifts the group later in place or cancels and re-books it in the target session under that session's ordinary rules; three hard rejections (moving anyone earlier than a published `expected_time`, a `completed`/`cancelled` source session, a `completed`/`no_show` appointment); explicit staff confirmation required in the shape of §7.9's over-capacity flow; no actor recorded. The route and its request/response schema are **not** written yet and `SessionVisitPolicy::adjust()` still denies, so §10's absent list now reads "rule approved, route not yet built" rather than "deferred". Timed interruptions reclassified from deferred to **unnecessary** — `pause`/`resume` already carry them. **§11 "Still UNRESOLVED" is now empty**: postponement is approved, and over-capacity warning history is approved as **not stored** (Spec §18.5) — no warnings table exists or may be added, and `is_over_capacity` plus the derived `over_capacity_count` remain the only record. No change to any existing endpoint, payload, or error code. |
| **v5 draft** | **2026-08-25** | **Aligned to Scheduling Spec v5 — breaking.** **The queue run is removed** (§7.3 rule 6): `queue_number` is assigned at **booking creation**, and `null` now arises only for a staff insertion between two already-numbered appointments. **New §7.8, `POST /sessions/{sessionVisit}/start`** — Start Today's Appointment Session: rejected with `422` before the planned start, records `actual_started_at`, freezes the pre-start delay, and is an **idempotent transition** returning `200` with existing state on a repeat *even with no `Idempotency-Key`*, never rewriting the timestamp; **no actor is recorded** and `started_by_staff_id` must not exist. Includes button-state guidance driven by `can_start`. **New §7.9, `POST /sessions/{sessionVisit}/visits`** — secretary booking, previously deferred: phone-based patient identity that **reuses** an existing patient and creates one only for an unknown phone, never overwriting a patient's registered name; channel by creation time so a staff booking is **not automatically Daily**; `requested_time` routing through the three placement routes with the 3-per-gap cap; and a warn-then-confirm over-capacity flow returning `OVER_CAPACITY_CONFIRMATION_REQUIRED` with both **current** and **resulting** figures, recomputed under lock on confirmation. **Session payload changes (§7.1):** adds `planned_start_at`, `actual_started_at`, `is_started`, `delay_minutes`, `can_start`, and **removes the session-level `is_over_capacity`** — a breaking change; use `capacity.over_capacity_count`, which is derived live and is never a database column. **§7.3 gains the per-appointment `is_over_capacity` definition** as an immutable creation-time snapshot, explicitly contrasted with the live session count, and documents that `expected_time` is available from the moment of booking. **§10's "Deliberately absent" list** loses secretary booking, patient creation, date/time selection, the over-capacity override, and queue allocation; postponement stays absent, and `VisitPolicy::create()` no longer denies unconditionally. **§11 rewritten**: the two stale UNRESOLVED items removed (both approved in Spec §6.3.1 and §8.2), the stale persistence note removed, and a "Removed in Spec v5" table added. |
| v1 draft | 2026-08-21 | Initial contract. Full booking configuration restricted to `GET\|PATCH /api/v1/staff/clinics/{clinic}/settings`; standard envelope introduced for all `/api/v1` endpoints; booking creation, over-capacity override, mid-queue insertion, and postponement deferred under Policy §20 |
| v2 draft | 2026-08-22 | Aligned to the approved Scheduling Algorithm specification. Daily Capacity redefined as `max_patients − advance booked at window-open` (§6.2), superseding the quota-based derivation. Daily-window opening documented as clinic-configured (one day before *or* same day); closure moved to the earliest of midpoint / staff stop / Daily Capacity. `over_capacity_count` documented as live and total-based. Queue ordering rewritten for the internal-key vs `queue_number` split, including the unassigned state. `expected_time` added with the never-earlier invariant. `deferred` defined as *late*, and "consult this patient now" documented as status-only. `no_show_score` removed from responses. `Idempotency-Key` added; booking cutoff explicitly dropped. §11 rewritten from a governance block to an approved-rules summary. **No schema changes specified.** |
| v3 draft | 2026-08-22 | **Queue run moved from Daily-window close to session start** — the window's state no longer determines when numbers are assigned. **Insertion split into two mechanisms**: uncapped post-start Daily claims (§8.4-equivalent) versus staff-directed gap-based insertion, now capped at 3 per gap with a 4th request rejected — supersedes the prior "no limit on insertions" statement. Idempotency-Key contract fully specified (24-hour retention, same/different-payload behavior). `deferred` now documented as staff-only visibility; the Patient API exposes a safe equivalent instead (see `PATIENT_API_DOCS.md`). Queue-run execution set to scheduled-primary, lazy-fallback-only. §11's UNRESOLVED list narrowed accordingly. |
| v3 draft | 2026-08-22 | **`GET /sessions?date=` replaced by `GET /sessions/by-date/{date}`**, returning one session object interpreted in the clinic timezone, `404` when the day has none and `422` for a malformed date; `GET /sessions/{sessionVisit}` retained for known ids. **Manual session completion removed** — `POST /sessions/{sessionVisit}/complete` is gone and `SessionVisitPolicy::complete()` denies unconditionally; a session now completes automatically once no appointment is `booked`, `called`, `in_progress` or `deferred`, evaluated atomically under a row lock inside the appointment write, never on the clock (§7.5). Terminal vs non-terminal appointment states defined explicitly. `pause`/`resume` unchanged in behaviour and documented as status-only, with repeat actions refused rather than re-applied. §8.1 and §8.2 responses now nest the appointment under `data.visit` and add `data.session`. Postponement and timed interruptions documented as deferred (§7.7). Secretary booking and patient creation remain deferred and are listed explicitly in §10. |

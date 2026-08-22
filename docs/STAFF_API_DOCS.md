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
| `INVALID_STATUS_TRANSITION` | 409 | Appointment cannot move to that status |
| `CANCELLATION_NOT_ALLOWED` | 409 | Appointment cannot be cancelled in its current state |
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
| `daily_booking_opens_minutes_before` | **The clinic employee configures when the daily window opens.** It may open one day before the session or on the same day — there is no fixed opening time and no mandatory one-day-before rule. Expressed as minutes before the session's planned start (`1440` = one day before). This is what patients see as `daily_booking_opening_time`, computed per session |
| `daily_booking_closes_minutes_before` | **Superseded as the closing authority.** Per Scheduling Spec §7.2 the daily window closes at the **earliest** of: the session midpoint, an employee stopping intake, or Daily Capacity being reached — and the midpoint close is automatic. This field no longer determines closure. Its retained configuration role is **UNRESOLVED** pending the deferred data-model pass |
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
| `daily_booking_opens_minutes_before` | `nullable\|integer\|between:0,1440` |
| `daily_booking_closes_minutes_before` | `nullable\|integer\|between:0,1440\|lte:daily_booking_opens_minutes_before` |
| `allow_patient_time_selection` | `boolean` |
| `doctor_id`, `governorate_id`, `status`, `clinic_id` | **`prohibited`** |

The prohibited fields are administrative and belong to the system-admin panel. Sending any of them returns `422` — they are not silently ignored. In particular, `status` is the clinic's **subscription** state: staff cannot activate or deactivate their own subscription, so a staff client must not offer a control for it.

`daily_booking_opens_minutes_before` is the employee's choice of when the daily window opens, counted backwards from the session start — `1440` opens it one day before, a smaller value opens it on the same day. Both are valid; MedLink imposes no fixed opening time.

`daily_booking_closes_minutes_before` retains its `lte` validation for now, but **it no longer governs closure.** Closure is the earliest of the session midpoint, an employee stopping intake, or Daily Capacity being reached (Scheduling Spec §7.2). Whether this field is repurposed or retired is **UNRESOLVED** and belongs to the deferred data-model pass.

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
| `max_patients` | `nullable\|integer\|between:1,1000` |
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

`DELETE` soft-deletes the template. **Already-generated sessions and their bookings are unaffected** — each session snapshots its own capacity when created, so editing or deleting a template never changes a day that is already running or already booked.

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
| `200` | The session for that date |
| `404 NOT_FOUND` | Your clinic has no session on that date — **or** the date belongs to another clinic's session. The two are indistinguishable by design, so a probe cannot confirm another clinic's schedule |
| `422 VALIDATION_FAILED` | The date is not `YYYY-MM-DD`. Deliberately distinct from `404`, so a client can tell a bad request from an empty day |

> **Clinics with two sittings.** The schema permits more than one session per date — the unique key is (clinic, date, start time) — for a clinic running a morning and an evening sitting. This endpoint returns the **earliest by start time**. Reach the second one with §7.2 using its id. If your clinics routinely run two sittings a day, say so: this contract would need to return both.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "id": 812, "clinic_id": 45, "schedule_template_id": 7,
    "session_date": "2026-08-23", "start_time": "09:00", "end_time": "13:00",
    "status": "open", "is_over_capacity": false, "is_past_planned_end": false,
    "capacity": {
      "max_patients": 20, "booked_count": 14, "remaining_capacity": 6,
      "advance_booking_quota": 12, "advance_count": 11, "daily_count": 3,
      "remaining_advance_quota": 1, "over_capacity_count": 0
    }
  }
}
```

### 7.2 Session detail by id

```
GET /api/v1/staff/sessions/{sessionVisit}
```

**Retained** for an already-known id: it is how the queue screen reloads its header without re-deriving the date, and the only way to reach a clinic's second sitting on a date. Same payload as §7.1.

**Access:** `auth:staff`, both roles, own clinic. A cross-clinic id is refused.

`max_patients` and `advance_booking_quota` are the values **snapshotted onto the session when it was materialized**, not the template's current values — so editing a template never retroactively changes a day already in progress.

Counter semantics, stated so clients do not recompute them:

- `booked_count` — active, non-cancelled, non-soft-deleted appointments.
- `remaining_capacity` — `max_patients − booked_count`; `null` when unlimited. May be negative when over-capacity additions exist.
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

Appointments are returned **ordered strictly by `internal_queue_number` ascending**. The response field `ordering` states this explicitly. Five rules follow from Policy §3, §11 and §16.1:

1. **One unified queue per session.** `booking_channel` is *never* part of the sort. Advance and daily patients are interleaved in a single sequence. Do not group or sort by channel — doing so would show a different order than the clinic is working.
2. **Numbers are stable.** Once assigned, a patient's number never changes. Reading this endpoint, cancelling an appointment, and every session lifecycle action all leave existing numbers untouched.
3. **The sequence may contain gaps.** A cancelled appointment keeps its number — cancellation is a status change, not a deletion. Cancelled rows are excluded unless `include_cancelled=true`, so `1, 2, 4, 5` is a normal, correct response. **Render `internal_queue_number` exactly as given. Never use the array index as the displayed number.**
4. **Two distinct values exist, and only one of them orders the queue.** `internal_queue_number` is the **internal ordering key** — it is the sort authority and the only thing that determines order. `queue_number` is the **stable patient-facing integer**, an identity rather than a sort field. Never sort by `queue_number`, and never sort by `expected_time` (Scheduling Spec §12.7).
5. **`queue_number` may be absent.** It is `null` from booking creation until the queue run assigns it, and a patient inserted *after* the queue run stays `null` until they are called (Scheduling Spec §5). Render an unassigned patient by position, never with a placeholder number — a patient must never be shown a number that later changes.
6. **The queue run happens at session start, not at Daily-window close.** These are independent: the Daily window governs when Daily bookings may be accepted, and may still be open at session start or close before it — either way, the queue run assigns numbers at session start regardless (Scheduling Spec §7.3). Do not describe the queue as running when the Daily window closes.
7. **Two insertion mechanisms exist, and only one has a cap.** A patient-created Daily booking made after session start claims the next available Daily slot in the pre-computed distribution pattern — no limit, bounded only by Daily Capacity (Spec §8.4). A staff-directed insertion at a chosen time is capped at **3 per gap** between the same two originally-adjacent appointments; a 4th is rejected with a clear error (Spec §8.5). Mid-queue insertions of either kind are interleaved by the internal key, appearing in the correct place without any existing value changing.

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
    "items": [
      {
        "id": 9001,
        "internal_queue_number": 1,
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
        "internal_queue_number": 2,
        "status": "in_progress",
        "patient": { "id": 733, "full_name": "رنا العلي", "phone": "+963944556677",
                     "gender": "female", "date_of_birth": null },
        "attendee_name": "والدة المريضة",
        "booking_channel": "daily",
        "is_over_capacity": false,
        "booked_by_staff": { "id": 22, "full_name": "ميساء ناصر" },
        "booked_at": "2026-08-21T07:41:03+03:00",
        "checked_in_at": "2026-08-21T09:15:00+03:00",
        "called_at": "2026-08-21T09:20:00+03:00",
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

Cancellations, no-shows, unfilled gaps, and unusually fast consultations **advance nobody**. An out-of-turn consultation ("consult this patient now", or an emergency) is counted once, through the next normal completion — never as an immediate second recalculation (Scheduling Spec §12.5).

### 7.4 Session lifecycle — pause and resume

```
POST /api/v1/staff/sessions/{sessionVisit}/pause
POST /api/v1/staff/sessions/{sessionVisit}/resume
```

**Access:** `auth:staff`, both roles, own clinic. Throttle `api-write`. No request body.

**These change one column and nothing else.** They do not postpone appointments, do not renumber patients, do not touch the internal ordering key, and do not rewrite any `expected_time`. A test asserts every appointment's number and status is byte-identical across a pause/resume cycle.

| Action | Transition | Meaning |
|---|---|---|
| `pause` | `open → paused` | Temporary halt — the doctor stepped out. Existing appointments are untouched; new bookings are refused while paused |
| `resume` | `paused → open` | Resume intake |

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

### 7.5 Session completion — automatic, never manual

**There is no completion endpoint.** `POST /sessions/{sessionVisit}/complete` has been **removed** and returns `404`. A session cannot be completed by request, and `SessionVisitPolicy::complete()` denies every actor unconditionally.

A session moves to `completed` **only by derivation**, evaluated automatically after any appointment status change or cancellation. All of the following must hold:

1. The session is `open` or `paused`.
2. The session has **at least one** appointment. An empty session is never completed — otherwise every unbooked future session would close the moment anything touched it.
3. **No appointment is in a non-terminal state.**

#### Terminal vs non-terminal appointment states

| Set | States | Meaning |
|---|---|---|
| **Non-terminal** | `booked`, `called`, `in_progress`, `deferred` | The clinic still owes this patient a consultation. **Any one of these keeps the session open** |
| **Terminal** | `completed`, `no_show`, `cancelled` | A final outcome is recorded; the appointment will not be worked again |

`deferred` is non-terminal on purpose. Spec §10 defines it as *turn passed, patient present and waiting* — the patient is physically in the waiting room. Treating it as finished would close the day out from under them.

#### What completion does not depend on

- **Not the clock.** The planned `end_time` is never a deadline (Spec §15). A session whose work is done completes immediately, even hours before its scheduled end; a session past its scheduled end with work outstanding stays open, and no warning is raised.
- **Not a person's judgement.** Removing manual completion is the point: it makes "day closed while a patient waited" unrepresentable.

#### Atomicity

The evaluation runs inside the same transaction as the appointment write, and takes a row lock on the session before counting. Two staff members finishing the last two appointments concurrently therefore serialise: the second sees the first's write, and exactly one completion occurs. Re-evaluating an already-completed session is a no-op, and a `cancelled` session is never reclassified as `completed`.

#### How a client learns about it

Both `PATCH /visits/{visit}/status` (§8.1) and `POST /visits/{visit}/cancel` (§8.2) return the owning session's resulting state alongside the appointment, so no extra request is needed:

```json
{
  "success": true, "message": "تم تحديث حالة الموعد.", "errors": null,
  "data": {
    "visit": { "id": 9002, "internal_queue_number": 2, "status": "completed", "…": "…" },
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

`action` accepts **only** `cancel_day`. Postponing — moving patients to another date — requires the delay-propagation rules of Spec §12 and the internal ordering key of §8.2, neither of which is implementable yet. See §7.7.

Only non-terminal appointments are cancelled; already-completed ones keep their recorded outcome. Nobody is renumbered: each cancelled row keeps its queue number, so the sequence legitimately gains gaps.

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

### 7.7 Postponement and timed interruptions — deferred

Neither is implemented, and no route exists for either. `SessionVisitPolicy::adjust()` denies unconditionally, and tests assert the routes are absent.

| Capability | Why it is deferred |
|---|---|
| Same-day or next-day **postponement** of appointments | Needs Spec §12 delay propagation *and* the internal ordering key of §8.2, whose gap width and rebalance trigger are **UNRESOLVED** (§20 item 4). Moving patients without it would renumber people, violating the stable-number invariant |
| **Timed interruption** (consultations paused for a period) | Spec §14.2 approves the *behaviour* — the interruption's duration is added to accumulated delay — but explicitly defers **where that duration is recorded** to a separate data-model pass. There is nowhere to store it, so the rule cannot be applied |

Neither will be added by guessing. `pause`/`resume` are the operational controls available today, and they deliberately do not stand in for postponement: pausing changes no appointment.

---

## 8. Appointment Management

### 8.1 Update appointment status

```
PATCH /api/v1/staff/visits/{visit}/status
```

**Purpose.** Drives the queue as the clinic works through it.

| Field | Validation |
|---|---|
| `status` | `required\|in:called,in_progress,completed,no_show,deferred` |

`booked` cannot be re-set, and `cancelled` has its own endpoint (§8.2). Any other value returns `422`.

Timestamps are recorded automatically: `called` sets `called_at`, `in_progress` sets `started_at`, `completed` sets `ended_at`.

**A status change never changes any queue number** — neither this appointment's nor anyone else's.

#### `deferred` means *late* — turn passed, patient present and waiting

Scheduling Spec §10 defines `deferred` as the representation of a **late patient**: their turn has passed and they are waiting at the clinic. Setting it records lateness and nothing else.

A late patient:
- **Keeps their `queue_number`.** No renumbering, ever.
- Is **never** automatically moved to the end of the queue, automatically renumbered, or automatically marked `no_show`.
- Causes **no other patient to be pulled forward.**

Staff have exactly two actions for a late patient: cancel them (§8.2), or consult them now.

#### "Consult this patient now"

Admitting a waiting patient out of turn is done by setting `in_progress` on that appointment. It is a **status-only** operation:

- `queue_number` is untouched.
- The internal ordering key is untouched.
- Nobody else is renumbered or repositioned.
- The time it consumes reaches later appointments through the next normal completion — it does **not** trigger its own immediate Expected Time recalculation (Scheduling Spec §12.5).

This is the only mechanism by which a patient is seen earlier than published, and it changes no times and no numbers for anyone else.

```json
{ "status": "in_progress" }
```

```json
{
  "success": true, "message": "تم تحديث حالة الموعد.", "errors": null,
  "data": { "id": 9002, "internal_queue_number": 2, "status": "in_progress",
            "called_at": "2026-08-21T09:20:00+03:00",
            "started_at": "2026-08-21T09:21:30+03:00", "ended_at": null }
}
```

**A status change never changes any queue number**, neither this appointment's nor anyone else's.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | Value outside the allowed set |
| 409 | `INVALID_STATUS_TRANSITION` | Not reachable from the current status |
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | Appointment in another clinic |

### 8.2 Cancel an appointment

```
POST /api/v1/staff/visits/{visit}/cancel
```

| Field | Validation |
|---|---|
| `cancellation_reason` | `required\|string\|max:255` |

A reason is **required** for staff cancellations so the action is attributable — unlike patient cancellations, where it is optional.

Policy behaviour (§13, §14):

- **Before the appointment day** — the slot is freed and returns to advance availability.
- **On the appointment day** — advance capacity is **not** reopened. An operational gap is created, which staff may use for a patient physically present at the clinic.
- **No renumbering.** The cancelled appointment keeps its number and every other patient's number is unchanged.

```json
{ "cancellation_reason": "المريض اعتذر عن الحضور" }
```

```json
{
  "success": true, "message": "تم إلغاء الموعد.", "errors": null,
  "data": { "id": 9004, "internal_queue_number": 4, "status": "cancelled",
            "cancellation_reason": "المريض اعتذر عن الحضور",
            "cancelled_on_appointment_day": true }
}
```

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `CANCELLATION_NOT_ALLOWED` | Already completed or cancelled |
| 422 | `VALIDATION_FAILED` | Missing or over-long reason |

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
| POST | `/api/v1/staff/sessions/{sessionVisit}/pause` | doctor, secretary |
| POST | `/api/v1/staff/sessions/{sessionVisit}/resume` | doctor, secretary |
| POST | `/api/v1/staff/sessions/{sessionVisit}/cancel-day` | doctor, secretary |
| PATCH | `/api/v1/staff/visits/{visit}/status` | doctor, secretary |
| POST | `/api/v1/staff/visits/{visit}/cancel` | doctor, secretary |
| GET | `/api/v1/staff/patients` | doctor, secretary |
| GET | `/api/v1/staff/patients/{clinicPatient}` | doctor, secretary |

### Deliberately absent

Every one of these returns `404`, and a test asserts the route does not exist.

| Absent endpoint | Why |
|---|---|
| `POST /api/v1/staff/sessions/{sessionVisit}/complete` | Removed. Completion is derived, never asserted — §7.5 |
| `GET /api/v1/staff/sessions` | Replaced by `GET /sessions/by-date/{date}` — §7.1 |
| `POST /api/v1/staff/sessions/{sessionVisit}/visits` | **Secretary booking — deferred.** Needs the unassigned `queue_number` state (Spec §5) and the internal ordering key (§8.2), both requiring schema work that §19 excludes from the approved pass, plus the idempotency contract that remains **UNRESOLVED** (§17) |
| `POST /api/v1/staff/visits` | Same as above |
| Patient creation from the staff API | Not in this pass. A staff member cannot create a patient record; patients self-register through the OTP flow |
| Appointment date/time selection, over-capacity override, queue allocation | All depend on the blocked distribution and numbering work above |
| `POST /api/v1/staff/sessions/{sessionVisit}/postpone` | Deferred — §7.7 |
| Timed interruption | Deferred — §7.7 |

`VisitPolicy::create()` and `SessionVisitPolicy::adjust()` and `::complete()` all deny unconditionally, so adding any of these routes later cannot silently enable the capability without also changing its policy.

---

## 11. Scheduling Rules — Approved, and What Remains Open

The scheduling rules are now approved in [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](SCHEDULING_ALGORITHM_SPECIFICATION.md). The blanket governance block previously imposed by Booking Policy §20 is **lifted** for everything that specification settles.

### Approved and no longer blocked

| Capability | Governing rule |
|---|---|
| Advance / Daily distribution and the fixed ratio | Spec §6 |
| Daily Capacity (`max_patients − advance booked at window-open`) | Spec §6.1 |
| Daily-window opening (clinic-configured) and closing (earliest of midpoint — by planned duration — staff stop, Daily Capacity) | Spec §7.1, §7.2 |
| **The queue run — triggered by session start, independent of the Daily window's state** | Spec §7.3 |
| Queue-run execution mode: scheduled is primary, lazy is recovery-fallback only | Spec §7.5 |
| Queue-number lifecycle, including the unassigned state and its exact patient-facing copy | Spec §5 |
| Post-start Daily claims against the distribution pattern, uncapped, bounded by Daily Capacity | Spec §8.4 |
| Staff-directed gap-based insertion, capped at 3 per gap, 4th request rejected | Spec §8.5 |
| Staff manual additions, including after the window closes | Spec §9 |
| Late-patient handling via `deferred` (staff-visible) / a safe patient-facing equivalent, and "consult this patient now" | Spec §10, §8.1 above |
| Cancellation and no-show behavior | Spec §11 |
| `expected_time`, delay accumulation, the never-earlier invariant, and the no-shared-Expected-Time rule | Spec §12, §12.7, §13 |
| Emergency and interruption handling, with staff-specified interruption duration | Spec §14 |
| Session continuation past the planned end, with no warning | Spec §15 |
| Over-capacity count and the exceed-count warning | Spec §18 |
| The full Idempotency-Key contract | Spec §17 |

### Still UNRESOLVED — do not implement

1. **The exact general-case distribution accumulator** (Spec §6.3). Required inputs, rounding direction, and the one-Advance/zero-Advance special cases are approved; the position-allocation function for two-or-more Advance appointments is not.
2. **Internal-key gap width and rebalance trigger** for staff-directed insertion (Spec §8.5). The 3-per-gap cap likely simplifies this, but the exact width is not decided.

**Persistence — excluded from this documentation pass by direction, not open policy questions:** where idempotency keys, unassigned queue numbers, and staff-entered interruption durations are stored (Spec §17, §5, §14.2).

### Endpoint status

Booking creation, over-capacity override, walk-in insertion, gap filling, and postponement are **unblocked by rule** but their request and response schemas are not yet written into this document, and the data-model work supporting the unassigned queue-number state and the internal ordering key is **deferred to a separate authorized pass**.

**For client developers:** the *rules* above are stable and safe to design against. Do not build against a guessed booking *payload* — the schemas will be added here before implementation.

---

## 12. Change Log

| Version | Date | Change |
|---|---|---|
| v1 draft | 2026-08-21 | Initial contract. Full booking configuration restricted to `GET\|PATCH /api/v1/staff/clinics/{clinic}/settings`; standard envelope introduced for all `/api/v1` endpoints; booking creation, over-capacity override, mid-queue insertion, and postponement deferred under Policy §20 |
| v2 draft | 2026-08-22 | Aligned to the approved Scheduling Algorithm specification. Daily Capacity redefined as `max_patients − advance booked at window-open` (§6.2), superseding the quota-based derivation. Daily-window opening documented as clinic-configured (one day before *or* same day); closure moved to the earliest of midpoint / staff stop / Daily Capacity. `over_capacity_count` documented as live and total-based. Queue ordering rewritten for the internal-key vs `queue_number` split, including the unassigned state. `expected_time` added with the never-earlier invariant. `deferred` defined as *late*, and "consult this patient now" documented as status-only. `no_show_score` removed from responses. `Idempotency-Key` added; booking cutoff explicitly dropped. §11 rewritten from a governance block to an approved-rules summary. **No schema changes specified.** |
| v3 draft | 2026-08-22 | **Queue run moved from Daily-window close to session start** — the window's state no longer determines when numbers are assigned. **Insertion split into two mechanisms**: uncapped post-start Daily claims (§8.4-equivalent) versus staff-directed gap-based insertion, now capped at 3 per gap with a 4th request rejected — supersedes the prior "no limit on insertions" statement. Idempotency-Key contract fully specified (24-hour retention, same/different-payload behavior). `deferred` now documented as staff-only visibility; the Patient API exposes a safe equivalent instead (see `PATIENT_API_DOCS.md`). Queue-run execution set to scheduled-primary, lazy-fallback-only. §11's UNRESOLVED list narrowed accordingly. |
| v3 draft | 2026-08-22 | **`GET /sessions?date=` replaced by `GET /sessions/by-date/{date}`**, returning one session object interpreted in the clinic timezone, `404` when the day has none and `422` for a malformed date; `GET /sessions/{sessionVisit}` retained for known ids. **Manual session completion removed** — `POST /sessions/{sessionVisit}/complete` is gone and `SessionVisitPolicy::complete()` denies unconditionally; a session now completes automatically once no appointment is `booked`, `called`, `in_progress` or `deferred`, evaluated atomically under a row lock inside the appointment write, never on the clock (§7.5). Terminal vs non-terminal appointment states defined explicitly. `pause`/`resume` unchanged in behaviour and documented as status-only, with repeat actions refused rather than re-applied. §8.1 and §8.2 responses now nest the appointment under `data.visit` and add `data.session`. Postponement and timed interruptions documented as deferred (§7.7). Secretary booking and patient creation remain deferred and are listed explicitly in §10. |

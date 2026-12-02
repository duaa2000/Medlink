# MedLink — Patient API Documentation

**Status:** Draft contract for review · **Version:** v1 · **Audience:** Flutter mobile developers and Blade/JS web developers

---

## 1. Purpose and Scope

This document is the complete API contract for **patient-facing** MedLink endpoints: clinic and doctor discovery, availability lookup, the patient's own profile, and their own appointments. Clinic-staff endpoints are documented separately in [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md).

The same endpoints serve the Flutter application and the Blade patient dashboard. Neither client may reimplement business rules.

> **The server is the sole authority** for availability, capacity, booking classification, queue values, and expected times. Clients display server results. A client must never compute booking order, availability, queue position, or expected time locally, and must never cache availability across requests.

### Related documents

| Document | Covers |
|---|---|
| [`API_patient _login_Documentation.md`](./API_patient%20_login_Documentation.md) | Patient authentication flows (OTP, refresh, logout) — still authoritative |
| [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) | Clinic staff endpoints |
| [`PATIENT_SSE_DOCS.md`](./PATIENT_SSE_DOCS.md) | Real-time updates (SSE) for the patient's own appointments |
| [`ARCHITECTURE.md`](./ARCHITECTURE.md) | System architecture |
| `MedLink_Booking_Policy.docx` | Domain rules referenced throughout as "Policy §n" |

---

## 2. Base URL and Versioning

| Surface | Base path | Response format |
|---|---|---|
| **Versioned API** (this document) | `/api/v1` | Standard envelope (§4) |
| **Legacy authentication** | `/api` | Flat ad-hoc JSON — unchanged, see the login document |

The eight pre-existing authentication endpoints (`/api/patient/auth/request-otp`, `/api/patient/auth/verify-otp`, `/api/patient/me`, `/api/auth/refresh`, `/api/auth/logout`, `/api/user`, and the two staff auth routes) keep their original flat payloads permanently. Everything under `/api/v1` uses the envelope in §4.

New client code should prefer `/api/v1/patient/me` over the legacy `/api/patient/me`; both work.

---

## 3. Headers

Every request:

```
Accept: application/json
```

Every authenticated request:

```
Authorization: Bearer <access_token>
```

Every request with a body:

```
Content-Type: application/json
```

Booking creation additionally requires an idempotency key:

```
Idempotency-Key: <client-generated key>
```

The key is scoped to endpoint + clinic + the authenticated patient. Replaying the same key with the **same payload** returns the **original booking** instead of creating a second one, so retrying after a timeout is safe. Replaying the same key with a **different payload** returns `409 Conflict` and does not modify the original booking. Keys are retained 24 hours. The app should generate the key once per booking attempt and reuse it across retries, not generate a new one on each retry (Scheduling Spec §17).

---

## 4. Standard Response Envelope

Every `/api/v1` response has **exactly four top-level keys**, always present.

### Success

```json
{
  "success": true,
  "message": "optional human-readable string, or null",
  "data": {},
  "errors": null
}
```

### Error

```json
{
  "success": false,
  "message": "human-readable summary",
  "data": null,
  "errors": {
    "code": "VALIDATION_FAILED",
    "details": { "full_name": ["حقل الاسم مطلوب."] }
  }
}
```

`errors.code` is a stable machine-readable string — branch on it, never on `message`, which is localized and may change.

### Pagination

Paginated endpoints nest their list inside `data`:

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [],
    "pagination": { "current_page": 1, "per_page": 15, "total": 48, "last_page": 4, "has_more": true }
  }
}
```

### Error codes

| `errors.code` | HTTP | Meaning |
|---|---|---|
| `VALIDATION_FAILED` | 422 | Request failed validation. `details` is keyed by field name |
| `UNAUTHENTICATED` | 401 | Missing, expired, invalid, or revoked access token |
| `PHONE_NOT_VERIFIED` | 403 | Patient account has no verified phone |
| `FORBIDDEN` | 403 | Authenticated but not permitted for this resource |
| `NOT_FOUND` | 404 | Resource does not exist or is not visible to you |
| `METHOD_NOT_ALLOWED` | 405 | Wrong HTTP verb |
| `CONFLICT` | 409 | Request conflicts with current state |
| `SESSION_NOT_ACTIVE` | 409 | Session is not in a state that permits this |
| `CANCELLATION_NOT_ALLOWED` | 409 | Appointment cannot be cancelled in its current state |
| `RATE_LIMITED` | 429 | Throttled. Honour the `Retry-After` header |
| `SCHEDULING_RULE_NOT_SPECIFIED` | 501 | Reserved for the few rules still marked UNRESOLVED in the Scheduling Algorithm specification (§11). No longer a blanket block |
| `SERVER_ERROR` | 500 | Unexpected failure. Never contains internal detail |

### Client rules

- **Keys are never omitted.** A field with no value is `null`. Do not treat an absent key and a `null` key as different — model every documented field as nullable-but-present.
- `404` never echoes an internal model or class name.
- `500` never contains an exception message, file path, or stack trace outside local development.

---

## 5. Authentication and Token Lifecycle

Authentication is unchanged — see [`API_patient _login_Documentation.md`](./API_patient%20_login_Documentation.md) for the OTP request, OTP verification, refresh, and logout flows.

Two rules that apply to every endpoint in this document:

**Guard scoping.** Patient and clinic-staff tokens are **not interchangeable**. A patient access token is rejected with `401 UNAUTHENTICATED` on any `/api/v1/staff/**` route, and a staff token is rejected on any `/api/v1/patient/**` route. Previously both were accepted on some routes; they are not any more.

**Phone verification.** Every `/api/v1/patient/**` route additionally requires `phone_verified_at` to be set. An unverified account receives `403 PHONE_NOT_VERIFIED` and must complete the OTP flow again.

**Refresh handling** belongs to the shared API client, never to individual screens: on `401`, call `POST /api/auth/refresh` once, replace **both** stored tokens, retry the original request once. If refresh fails, clear both tokens and return to Login. Concurrent failures must await one shared refresh, not fire several.

### Rate limits

| Scope | Limit |
|---|---|
| Public endpoints (§6) | 60 requests/minute per IP |
| Authenticated reads | 120 requests/minute per patient |
| Authenticated writes | 20 requests/minute per patient |

---

## 6. Public Endpoints

No authentication required.

### 6.1 List governorates

```
GET /api/v1/governorates
```

Reference data for the governorate picker: the 14 Syrian governorates, active ones only. Safe to cache client-side for the app session.

```json
{
  "success": true, "message": null, "errors": null,
  "data": { "items": [ { "id": 1, "code": "Damascus", "name_ar": "دمشق" } ] }
}
```

### 6.2 List specializations

```
GET /api/v1/specializations
```

Active specializations, for the discovery filter. Cacheable for the app session.

```json
{
  "success": true, "message": null, "errors": null,
  "data": { "items": [ { "id": 3, "name": "أطفال" } ] }
}
```

### 6.3 Search doctors

```
GET /api/v1/doctors
```

**Purpose.** The discovery/search screen. Returns active doctors who have at least one active clinic, paginated — **each with the full public detail of every clinic they practise at.**

> **This is the only request the discovery screen needs.** Because each result already carries its clinics, their working hours and their fees, the patient can pick a clinic and go straight to availability (§7) without a second call. §6.4 remains available for deep links and single-doctor refresh, but a client that lists doctors never has to call it.

**Access:** public.

| Query parameter | Validation | Notes |
|---|---|---|
| `q` | `nullable\|string\|max:100` | Matches doctor name |
| `specialization_id` | `nullable\|integer\|exists:specializations,id` | |
| `governorate_id` | `nullable\|integer\|exists:governorates,id` | Matches a doctor who has **any** clinic in that governorate. It selects *doctors*, and does **not** narrow the `clinics[]` each doctor returns — see below |
| `latitude` | `nullable\|numeric\|between:-90,90\|required_with:longitude` | |
| `longitude` | `nullable\|numeric\|between:-180,180\|required_with:latitude` | |
| `sort` | `nullable\|in:name,nearest` | `nearest` requires both coordinates, otherwise `422` |
| `page` | `nullable\|integer\|min:1` | Default `1` |
| `per_page` | `nullable\|integer\|between:1,25` | Default `10` |

`sort` accepts only the two listed values. Any other value — including a real column name — returns `422`.

**Page size.** The default is `10` and the maximum `25`, lower than a typical list endpoint because every result embeds its clinics and their weekly hours. Use `has_more` to drive infinite scroll.

**A doctor always serialises identically.** Filtering by `governorate_id` narrows *which doctors* appear, never which of their clinics are listed. A doctor practising in Damascus and Aleppo returns both clinics even under `?governorate_id=<Damascus>`, so the card always shows their complete footprint — and matches §6.4 byte for byte.

#### Response fields

Everything from §6.4's `clinics[]` applies unchanged here: the same fields, the same Sunday-first `working_hours` with `daily_booking_opening_time`, the same `phone_number`-is-`null`-when-hidden rule, and the same withheld internal configuration. The two endpoints share one server-side serialiser, so they cannot drift apart.

Per-doctor fields:

| Field | Type | Notes |
|---|---|---|
| `id`, `full_name`, `photo_url`, `specialization` | — | As in §6.4 |
| `clinic_count` | int | Number of clinics in `clinics[]` |
| `governorates[]` | array | Distinct governorates across those clinics — a convenience for a compact card header; the same data is inside `clinics[]` |
| `nearest_distance_km` | float \| null | `null` unless both coordinates were supplied. Measures the doctor's **closest** clinic |
| `clinics[]` | array | Every active clinic, in the §6.4 shape |

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [
      {
        "id": 12,
        "full_name": "د. ليلى حداد",
        "photo_url": "https://api.medlink.sy/storage/doctors/12.jpg",
        "specialization": { "id": 3, "name": "أطفال" },
        "clinic_count": 1,
        "governorates": [ { "id": 1, "code": "Damascus", "name_ar": "دمشق" } ],
        "nearest_distance_km": null,
        "clinics": [
          {
            "clinic_id": 45,
            "address": {
              "governorate": { "id": 1, "code": "Damascus", "name_ar": "دمشق" },
              "text": "المزة، شارع الجلاء، بناء 12، طابق 3",
              "latitude": "33.510414",
              "longitude": "36.278336"
            },
            "phone_number": "+963112345678",
            "working_hours": [
              { "day_of_week": "sunday", "start_time": "09:00", "end_time": "13:00", "daily_booking_opening_time": "07:30" }
            ],
            "is_available": true,
            "notes": "يرجى الحضور قبل الموعد بعشر دقائق وإحضار التقارير السابقة.",
            "examination_fee": "50000.00",
            "timezone": "Asia/Damascus"
          }
        ]
      }
    ],
    "pagination": { "current_page": 1, "per_page": 10, "total": 48, "last_page": 5, "has_more": true }
  }
}
```

`nearest_distance_km` is `null` unless both coordinates were supplied — which is the normal case today, since the app does not yet use geolocation. Ignore the field until it does.

**Clinic ordering** within a doctor is stable across requests, so a card does not reshuffle between pages or refreshes.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | `per_page` out of range, unknown `sort`, `sort=nearest` without coordinates, one coordinate without the other |
| 429 | `RATE_LIMITED` | Public throttle exceeded |

### 6.4 Doctor profile with clinics

```
GET /api/v1/doctors/{doctor}
```

**Purpose.** The single endpoint for the doctor-detail screen. One request returns the doctor's profile **and every clinic they practise at**, with public-only detail — enough for the patient to choose where to book.

**Access:** public. Only active, non-deleted doctors are returned.

> **Consolidation note.** This endpoint replaces the earlier `GET /api/v1/clinics` and `GET /api/v1/clinics/{clinic}`. There is no public clinic-by-id endpoint. A clinic always belongs to exactly one doctor, so the doctor is the entry point for public browsing.

> **Optional for list clients.** §6.3 now returns this same `clinics[]` payload for every doctor in the search results, so a client that lists doctors never needs to call this endpoint. It remains available for deep links into a single doctor and for refreshing one doctor without re-fetching a page.

#### Response fields

| Field | Type | Notes |
|---|---|---|
| `id` | int | Doctor id |
| `full_name` | string | |
| `photo_url` | string \| null | Absolute URL |
| `specialization` | object \| null | `{id, name}` |
| `clinics[]` | array | Every active clinic, see below |

Each entry in `clinics[]`:

| Field | Type | Notes |
|---|---|---|
| `clinic_id` | int | Use this for the availability endpoints in §7 |
| `address.governorate` | object \| null | `{id, code, name_ar}` |
| `address.text` | string \| null | Free-text street address |
| `address.latitude` | string \| null | Decimal string, 6 places |
| `address.longitude` | string \| null | Decimal string, 6 places |
| `phone_number` | string \| null | **`null` means the clinic chose not to publish its phone.** The key is always present. Hide the call button when `null` |
| `working_hours[]` | array | Weekly operating hours, ordered Sunday→Saturday then by start time |
| `working_hours[].day_of_week` | string | `sunday` … `saturday` |
| `working_hours[].start_time` | string | `HH:MM` |
| `working_hours[].end_time` | string | `HH:MM` |
| `working_hours[].daily_booking_opening_time` | string \| null | **When daily booking opens for that session.** The clinic employee configures this, and it may fall **one day before the session or on the same day** — so treat it as an absolute point in time, not necessarily a same-day clock time. `null` when the clinic does not accept daily bookings or has not configured an opening. Computed **per entry** — a clinic with a morning and an evening session has two different opening times. *(2026-09-16:* the clinic may now state its opening either as a fixed wall-clock time or as an offset from the session start — Scheduling Spec §7.1. This value follows whichever it configured, and its shape and meaning here are unchanged.*)* |
| `is_available` | boolean | **Whether the clinic's MedLink subscription is active.** `false` means the clinic is not currently subscribed and cannot be booked at all — hide it, or show it as unavailable with no booking action. It is **not** an opening-hours flag and **not** a capacity flag: a subscribed clinic outside its working hours, or one that is fully booked today, still returns `true`. For real bookability use §7 |
| `notes` | string \| null | Instructions for visitors. **Render as plain text, never as HTML** |
| `examination_fee` | string \| null | Decimal string, e.g. `"50000.00"` |
| `timezone` | string | IANA zone, e.g. `Asia/Damascus`. Interpret every time in this payload in this zone |

#### Fields deliberately not returned

Internal booking configuration is **never** exposed publicly: average consultation duration, advance booking window, advance quota, maximum patients, Daily Capacity, the daily-booking toggle and its configured opening offset, patient time-selection capability, and the raw clinic status. The only daily-window information that is public is `daily_booking_opening_time` above. Per-session capacity is not part of `working_hours`. These are available to authenticated clinic staff only — see [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) §5. Doctor phone and email are also never public.

Do not build UI that expects these fields on this endpoint.

#### Example

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "id": 12,
    "full_name": "د. ليلى حداد",
    "photo_url": "https://api.medlink.sy/storage/doctors/12.jpg",
    "specialization": { "id": 3, "name": "أطفال" },
    "clinics": [
      {
        "clinic_id": 45,
        "address": {
          "governorate": { "id": 1, "code": "Damascus", "name_ar": "دمشق" },
          "text": "المزة، شارع الجلاء، بناء 12، طابق 3",
          "latitude": "33.510414",
          "longitude": "36.278336"
        },
        "phone_number": "+963112345678",
        "working_hours": [
          { "day_of_week": "sunday",  "start_time": "09:00", "end_time": "13:00", "daily_booking_opening_time": "07:30" },
          { "day_of_week": "tuesday", "start_time": "16:00", "end_time": "20:00", "daily_booking_opening_time": "14:30" }
        ],
        "is_available": true,
        "notes": "يرجى الحضور قبل الموعد بعشر دقائق وإحضار التقارير السابقة.",
        "examination_fee": "50000.00",
        "timezone": "Asia/Damascus"
      },
      {
        "clinic_id": 61,
        "address": {
          "governorate": { "id": 9, "code": "Aleppo", "name_ar": "حلب" },
          "text": "الفرقان، شارع النيل",
          "latitude": null,
          "longitude": null
        },
        "phone_number": null,
        "working_hours": [
          { "day_of_week": "thursday", "start_time": "10:00", "end_time": "14:00", "daily_booking_opening_time": null }
        ],
        "is_available": false,
        "notes": null,
        "examination_fee": null,
        "timezone": "Asia/Damascus"
      }
    ]
  }
}
```

In the example above, clinic `61` has `is_available: false` — its subscription is inactive. Render it without a booking action, and do not call the availability endpoints in §7 for it. Clinic `45` is subscribed and bookable.

| Status | `errors.code` | Condition | Client behaviour |
|---|---|---|---|
| 404 | `NOT_FOUND` | Unknown, inactive, or deleted doctor | Show a not-found state |
| 429 | `RATE_LIMITED` | Public throttle | Honour `Retry-After` |

---

## 7. Patient Endpoints

All require `Authorization: Bearer <patient access_token>` and a verified phone.

### 7.1 Get own profile

```
GET /api/v1/patient/me
```

Validates the session and returns the authenticated patient. Called at app start, after OTP verification, and after a successful token refresh.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "id": 501,
    "phone": "+963991112233",
    "full_name": "سامر خليل",
    "date_of_birth": "1988-04-12",
    "gender": "male",
    "governorate": { "id": 1, "code": "Damascus", "name_ar": "دمشق" },
    "is_phone_verified": true,
    "created_at": "2026-07-02T14:31:07+03:00"
  }
}
```

| Status | `errors.code` | Client behaviour |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Shared client refreshes once, then retries |
| 403 | `PHONE_NOT_VERIFIED` | Clear session, restart the OTP flow |

### 7.2 Update own profile

```
PATCH /api/v1/patient/me
```

| Field | Validation |
|---|---|
| `full_name` | `required\|string\|min:3\|max:255` |
| `date_of_birth` | `nullable\|date\|after:1900-01-01\|before:today` |
| `gender` | `nullable\|in:male,female` |
| `governorate_id` | `nullable\|integer\|exists (active governorates only)` |
| `phone` | **`prohibited`** |

Sending `phone` returns `422`, it is not silently ignored. Phone changes must go through the OTP flow.

```json
{ "full_name": "سامر خليل", "date_of_birth": "1988-04-12", "gender": "male", "governorate_id": 1 }
```

Returns the same shape as §7.1 with `message: "تم تحديث البيانات بنجاح."`.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | Rule violation, or `phone` was sent |
| 429 | `RATE_LIMITED` | Write throttle |

### 7.3 Availability window — which days can take an Advance booking

```
GET /api/v1/patient/clinics/{clinic}/availability
```

**Purpose.** The date-picker data source. Returns the upcoming days at this clinic that can still take an **Advance booking**.

> ### Read this before using `remaining_capacity`
>
> **Every capacity number in this endpoint is Advance-booking capacity.** It is never Daily Capacity and never the session's total operational capacity. The response states this explicitly as `capacity_basis: "advance"`.
>
> A session can be nowhere near full and still return `remaining_capacity: 0` — because the Advance Quota is used up, or because the Daily window has opened and Advance booking is no longer reachable at all. That is correct, not a bug.

#### The three capacity ideas, kept apart

| Idea | Who sees it | Meaning |
|---|---|---|
| **Advance capacity** | Patients — this endpoint | How many more **Advance** bookings the session can take. Bounded by the Advance Quota *and* by total capacity, whichever is tighter (Scheduling Spec §18.1) |
| **Daily Capacity** | Nobody, currently | `C − A`, fixed once when the Daily window opens, from the Advance count held at that instant (§6.1). That historical count is not stored, so it cannot be reconstructed — this API never reports it |
| **Total capacity** | Clinic staff only | The session's planned total. Staff see it as `max_patients`; it is not a number a patient books against |

#### How it works

1. Read the clinic's configured advance booking window (default **7 days**).
2. Walk forward day by day from today, in the clinic's timezone.
3. A date is a **candidate** only if the clinic's weekly schedule has a session on that weekday. Unscheduled days are skipped and **do not count** toward the 7.
4. A session is returned only if **all three** hold:
   - the session is `open`;
   - its **Daily window has not opened yet** — Spec §2 defines an Advance booking as one created *before* that moment;
   - **Advance capacity remains**.
5. A day whose sessions all fail that test is skipped entirely and **does not consume one of the 7 slots**. So the 7 days returned are the nearest 7 genuinely Advance-bookable days, not the next 7 calendar days.
6. Stop after 7 available days, or at the hard **180-day calendar cap**, whichever comes first.
7. If the cap is reached with none found, `days` is `[]` and `no_availability` is `true`.

**The client cannot change the window.** There is no window parameter — the range is server-computed and recalculated on every request. Do not cache this response; capacity changes continuously.

| Field | Notes |
|---|---|
| `capacity_basis` | Always `"advance"`. Present so a client can never mistake these numbers for total capacity |
| `window_days` | The clinic's configured window, informational |
| `calendar_cap_date` | The 180-day hard limit the search stopped at |
| `no_availability` | `true` → display *"No appointments currently available, please try again later"*. A normal `200`, not an error |
| `days[].sessions[].session_visit_id` | May be `null` here. The day is scheduled but its concrete session row has not been generated yet — **this endpoint deliberately does not generate it**, since it scans up to 180 days and would otherwise create a row for every templated day in the horizon. Still bookable: call §7.4 for the chosen date, which always returns a real id. Never invent an id |
| `days[].sessions[].advance_booking_quota` | The Advance ceiling for the session, so a client can show "4 of 12 advance places left" without inferring it. `null` = no quota configured |
| `days[].sessions[].remaining_capacity` | Remaining **Advance** capacity. Always a number — capacity is mandatory, so there is no unlimited session. Never negative |
| `days[].sessions[].accepting_bookings` | `true` when the session can take an Advance booking right now. Always `true` here, because sessions that cannot are filtered out — it is returned for shape-compatibility with §7.4, where it varies |

> `accepting_bookings` intentionally ignores `end_time`. Per Booking Policy §12 the planned end is **not** a hard deadline — a session running past its scheduled end is not closed by that fact, and no warning is raised.

> **There is no booking cutoff.** A five-minute pre-boundary cutoff was considered and deliberately dropped (Spec §16). Bookability depends on the Daily-window state and capacity, never on proximity to a boundary.

> Once the Daily window has opened, a **clinic employee may still add patients manually**. That is a staff operation and never appears as patient-facing availability.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "clinic_id": 45,
    "timezone": "Asia/Damascus",
    "capacity_basis": "advance",
    "window_days": 7,
    "calendar_cap_date": "2027-02-19",
    "no_availability": false,
    "days": [
      {
        "date": "2026-08-23", "day_of_week": "sunday",
        "sessions": [
          { "session_visit_id": 812, "start_time": "09:00", "end_time": "13:00",
            "advance_booking_quota": 12, "remaining_capacity": 4, "accepting_bookings": true }
        ]
      },
      {
        "date": "2026-08-25", "day_of_week": "tuesday",
        "sessions": [
          { "session_visit_id": null, "start_time": "16:00", "end_time": "20:00",
            "advance_booking_quota": 10, "remaining_capacity": 10, "accepting_bookings": true }
        ]
      }
    ]
  }
}
```

In the first session, 8 of the 12 Advance places are taken, so 4 remain — even though the session's total capacity may leave far more places free overall. `2026-08-24` is absent: it is unscheduled, out of Advance capacity, or its Daily window has already opened. **Render only the dates returned.** Never fill gaps or extrapolate a calendar.

| Status | `errors.code` | Condition |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Token invalid — refresh once |
| 403 | `PHONE_NOT_VERIFIED` | Restart OTP flow |
| 403 | `FORBIDDEN` | Clinic is inactive |
| 404 | `NOT_FOUND` | Unknown clinic |

### 7.4 Availability for a single date

```
GET /api/v1/patient/clinics/{clinic}/availability/{date}
```

**Purpose.** After the patient picks a day, fetch that day's sessions, live **Advance** capacity, and Daily-window state — without re-fetching the whole window.

`{date}` is `YYYY-MM-DD`. It must be today or later and within 180 days; a malformed or out-of-range date returns `422` rather than an empty result, so the client can explain *why* the day is unavailable.

**This endpoint does not filter.** Unlike §7.3, every scheduled session on the date is returned — including ones with no Advance capacity left and ones whose Daily window has already opened. The patient asked about this date specifically, so the honest answer is the session plus the reason it cannot be booked in advance.

**Use this endpoint for today to learn whether today's Daily window is open.** There is no separate daily-availability endpoint, and deliberately so: `daily_booking` below already carries that state per session, and a second endpoint would duplicate it and risk the two disagreeing.

| Field | Notes |
|---|---|
| `capacity_basis` | Always `"advance"` |
| `allow_patient_time_selection` | **Capability flag only** — whether a time-preference UI should be offered at all. It carries no list of selectable times |
| `is_within_booking_window` | Whether this date is one of the Advance-bookable days §7.3 would return |
| `sessions[].max_patients` | The session's total capacity, for display context. **Not** what `remaining_capacity` counts against |
| `sessions[].booked_count` | All active appointments, both channels |
| `sessions[].advance_booked_count` | Active **Advance** appointments only — the number `remaining_capacity` is measured against |
| `sessions[].remaining_capacity` | Remaining **Advance** capacity. `0` once the Daily window opens. Always a number |
| `sessions[].accepting_bookings` | Whether this session can take an Advance booking right now |
| `sessions[].session_visit_id` | **Always a real integer here**, never `null`. Asking about a specific date generates the session row if it does not exist yet, so the id you need for §7.8 always comes back. This is the endpoint to call before booking |
| `sessions[].daily_booking` | Daily-window state — see below |

#### `daily_booking`

Reports only what the approved specification defines, and `null` for the rest rather than guessing.

| Field | Notes |
|---|---|
| `enabled` | Whether the clinic accepts Daily bookings at all |
| `opens_at` | ISO-8601. When the Daily window opens for this session. Configured by the clinic and may fall on the **previous day** (Spec §7.1). `null` when Daily booking is disabled or no opening offset is configured |
| `has_opened` | Whether `opens_at` has passed. `null` when there is no opening moment to compare against. **Once `true`, Advance booking is closed for this session** |
| `closes_at` | ISO-8601. When the Daily window closes for this session — see below. `null` only when Daily booking is disabled, since a window that does not exist has no closing moment |
| `is_open_now` | Whether the window is open at the moment of the request. `false`, never `null` — a disabled or unopened window is simply not open |
| `undetermined` | Names any field that could not be determined, so "unknown" is distinguishable from "not applicable". **Now always empty**, since both values above are determined |

**`closes_at` and `is_open_now` are determinate as of Spec v5.** All three of §7.2's closing triggers are now decided, so these fields carry real values rather than `null`:

1. **Session midpoint** — settled: the midpoint is computed from the session's **planned** duration measured from its **planned** start. A session that starts late does **not** push the midpoint later, and a session that has not started at all does not suspend it. *(Spec §7.2. The former note here cited "§20 item 8" as unresolved; §20 has no item 8 and the basis is settled — that citation was stale.)*
2. **Staff stopping intake** — an explicit employee action. **This trigger cannot currently fire:** MedLink has no field, control or endpoint by which staff stop intake, so nothing sets it. It is absent rather than unknown, and `is_open_now` never reflects it.
3. **Daily Capacity reached** — `C − A` as defined in Spec §6.1. In practice: no unclaimed position remains in the session.

`closes_at` reports the midpoint, which is the only trigger knowable in advance; `is_open_now` reflects whichever trigger has actually fired. The clinic's `daily_booking_closes_minutes_before` setting is still *not* the answer and is never published as `closes_at`.

> **The window may close before the doctor arrives.** If the Planned Start passes and staff have not started the session (Spec §7.6), the midpoint still arrives on schedule and Daily booking still closes. This is intended. Clients must not infer from `is_open_now: false` that examinations have begun — read `session_state` (§7.5) for that.

**Daily capacity is never exposed before the window opens.** While `has_opened` is `false`, this response reports Advance capacity only. Unused Daily capacity is not reserved for the patient, is not bookable, and must not be presented as either (Spec §7.7, invariant 16).

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "clinic_id": 45,
    "date": "2026-08-23",
    "day_of_week": "sunday",
    "timezone": "Asia/Damascus",
    "capacity_basis": "advance",
    "allow_patient_time_selection": false,
    "is_within_booking_window": true,
    "sessions": [
      {
        "session_visit_id": 812,
        "start_time": "14:00",
        "end_time": "18:00",
        "status": "open",
        "max_patients": 20,
        "booked_count": 14,
        "advance_booked_count": 8,
        "advance_booking_quota": 12,
        "remaining_capacity": 4,
        "accepting_bookings": true,
        "daily_booking": {
          "enabled": true,
          "opens_at": "2026-08-23T12:30:00+03:00",
          "has_opened": false,
          "closes_at": "2026-08-23T16:00:00+03:00",
          "is_open_now": false,
          "undetermined": []
        }
      }
    ]
  }
}
```

Read that session as: 20 places planned, 14 taken (8 advance + 6 daily), 12 advance places allowed, 8 used — so **4 Advance places remain**, and Advance booking stays open until 12:30, when the Daily window opens.

| Status | `errors.code` | Condition |
|---|---|---|
| 422 | `VALIDATION_FAILED` | Malformed date, past date, or beyond the 180-day cap |
| 200 | — | Valid date with no scheduled session → `sessions: []` |
| 403 | `FORBIDDEN` | Clinic is inactive |
| 404 | `NOT_FOUND` | Unknown clinic |

### 7.5 List own active appointments

```
GET /api/v1/patient/visits
```

Returns only the authenticated patient's own appointments. There is no patient-id parameter and no way to request another patient's records.

> **Active appointments only.** This endpoint returns exactly the four live states — `booked`, `called`, `in_progress`, `late`. Completed, no-show and cancelled appointments are **not** returned and cannot be requested. *(Amended 2026-10-05, Spec v11: an `in_progress` appointment returned here may carry `queue_number: null` and `expected_time: null` — see "`queue_number` and `expected_time`" below.)*
>
> `late` is included on purpose. It is the patient-facing name for *turn passed, patient present and waiting* (Scheduling Spec §10) — an appointment very much in progress from the patient's side. Internally the clinic tracks it as `deferred`, but **that staff-facing term is never sent to a patient and is not accepted as a filter value** (§9). Use `late`.
>
> **There is no appointment-history endpoint.** One has not been approved. A cancelled or completed appointment simply disappears from this list — clients should not treat that as an error or retain a stale copy.

| Query parameter | Validation |
|---|---|
| `status` | `nullable\|in:booked,called,in_progress,late` |
| `scope` | `nullable\|in:upcoming,past` — filters by the session's date, not by status |
| `page` | `nullable\|integer\|min:1` |
| `per_page` | `nullable\|integer\|between:1,50` |

Passing `completed`, `no_show` or `cancelled` as `status` returns **`422 VALIDATION_FAILED`**, not an empty list, so a client is told plainly that the value is outside this contract.

`GET /api/v1/patient/visits/{visit}` (§7.6) is unaffected: a patient may still read one of their own appointments by id in any status, which is what makes the cancellation response in §7.7 meaningful.

> **`cancellation_reason` can be `null` on a cancelled appointment.** *(2026-10-06.)* A clinic may now cancel an appointment without writing a reason (`STAFF_API_DOCS.md` §8.2), so a read by id of an appointment cancelled by the clinic may return `cancellation_reason: null` — as a patient cancellation without a reason always could. Hide the "reason" line when it is `null`; do not infer anything else from it. No other field or contract changed.

```json
{
  "success": true, "message": null, "errors": null,
  "data": {
    "items": [
      {
        "id": 9001,
        "clinic": {
          "clinic_id": 45,
          "doctor": { "id": 12, "full_name": "د. ليلى حداد" },
          "address": { "governorate": { "id": 1, "code": "Damascus", "name_ar": "دمشق" },
                       "text": "المزة، شارع الجلاء، بناء 12، طابق 3" },
          "phone_number": "+963112345678",
          "timezone": "Asia/Damascus"
        },
        "session": { "session_date": "2026-08-23", "start_time": "09:00", "end_time": "13:00", "status": "open" },
        "status": "booked",
        "booking_channel": "advance",
        "attendee_name": null,
        "queue_number": 7,
        "expected_time": "2026-08-23T10:30:00+03:00",
        "booked_at": "2026-08-16T10:22:41+03:00",
        "checked_in_at": null,
        "cancellation_reason": null,
        "session_state": {
          "doctor_started": false,
          "delay_minutes": 0,
          "message": "لم يبدأ الطبيب باستقبال المرضى بعد."
        }
      }
    ],
    "pagination": { "current_page": 1, "per_page": 15, "total": 3, "last_page": 1, "has_more": false }
  }
}
```

#### `queue_number` and `expected_time`

Both are returned, and both need care on the client.

**`queue_number` is normally present from the moment of booking.** *(Changed in Spec v5 — see the warning below.)* It is assigned **at booking creation**, inside the same request that creates the appointment, and is returned in that response. There is no waiting period and no later event that revises it.

> **Breaking change from Spec v1–v4.** Earlier revisions of this document said the number was assigned by a *queue run* at session start, and that every patient held `null` until then. **That mechanism has been removed.** There is no queue run. Session start assigns no number and changes no number. Clients written against the old behaviour — polling for a number to appear after the session begins — should be updated, though they remain correct in the narrow sense that they must still tolerate `null`.

**`queue_number` can be `null` in three different situations, and a client must tell them apart by `status` — never by the `null` alone.** *(Amended 2026-10-05, Spec v11: this paragraph used to say "in one case".)*

| Situation | What the appointment looks like | What to show |
|---|---|---|
| **Unnumbered staff insertion** — staff inserted the patient *between* two appointments that already hold numbers (Spec §8.5) | `status` is `booked` or `late` (still waiting) · `queue_number: null` · `expected_time` present | **"Queue number will be assigned when you are called."** — see the next paragraph |
| **Vacated place** *(Spec v8)* — the appointment was cancelled (including one postponed away) or recorded as a no-show | `status` is `cancelled` or `no_show` · `queue_number: null` · readable by id only (§7.6) | No number, and **not** the copy above — see "A cancelled appointment has no number" below |
| **Examined out of turn** *(new in Spec v11, 2026-10-05)* — the clinic took this patient into the room ahead of others who were still waiting | the **same appointment** (same `id`): `status: "in_progress"` · `queue_number: null` · `expected_time: null` — and later `completed`, with both still `null` | "You are now with the doctor" — no number, and not the copy above; see "An appointment examined out of turn gives up its number" below |

**Unnumbered staff insertion.** A patient inserted by staff *between* two appointments that already hold numbers has no number of its own to take — assigning one would either misrepresent their position or renumber their neighbours, both forbidden. Such a patient receives their number **when they are called**. While `null`, show the approved copy: **"Queue number will be assigned when you are called."** *(The wording changed in v5; the former copy referenced the queue run.)* Never substitute a placeholder, a provisional number, a computed guess, or the array index. Once a number appears it is permanent: MedLink will never show a patient one number and later replace it. *(Amended 2026-10-05, Spec v11: read "replace" as "replace with a different number". A number can be **withdrawn** in the vacated and out-of-turn cases of the table above, but it is never swapped for another. The "assigned when you are called" copy applies **only** while the appointment is still waiting — `booked` or `late` — and must never be shown for `in_progress`, `completed`, `cancelled` or `no_show`.)*

**A cancelled appointment has no number.** *(Spec v8.)* Wherever a cancelled, no-show or postponed-away appointment appears in a response, its `queue_number` is `null` — the number was given back to the place for its next occupant. This is not the "assigned when you are called" case: do not show that copy, and never render a number for it. Active appointments never lose or change their number — **with one exception**, below. *(Amended 2026-10-05, Spec v11: this sentence used to have no exception.)*

**An appointment examined out of turn gives up its number.** *(New in Spec v11, 2026-10-05.)* When clinic staff take a waiting appointment into the room while at least one other appointment that is still waiting sits ahead of it in the queue's internal order, that patient goes in ahead of them and **releases their place**. It is the **same appointment** — same `id`, same history, same SSE stream, with **no replacement appointment** (unlike a postponement, which ends one appointment and creates another: `PATIENT_SSE_DOCS.md` §7.1) — and it reads:

- `status: "in_progress"`, and later `completed`;
- `queue_number: null`, for the rest of the appointment's life — also once it is `completed`;
- `expected_time: null` — nothing further is expected of a patient who is already in the room.

```json
{
  "id": 9005,
  "status": "in_progress",
  "queue_number": null,
  "expected_time": null,
  "session_state": { "doctor_started": true, "delay_minutes": 0, "message": "بدأ الطبيب باستقبال المرضى." }
}
```

*(Only the fields that differ from the example above are shown; as always, no key is ever omitted.)*

Rules for the client — web and mobile behave identically, and every one of them is decided by the server:

- **Decide from `status`, never from the `null` alone.** `queue_number: null` on a waiting appointment (`booked`, `late`) means "assigned when you are called"; on `in_progress` it means the patient is in the room; on `completed`, `cancelled` and `no_show` there is no waiting copy at all.
- For `in_progress`, show the existing copy — *"you are now with the doctor"* (`أنت الآن مع الطبيب`) — with **no number** and "—" for the time when they are `null`. **Never** show *"Queue number will be assigned when you are called."* for it: no number is coming, and the patient is already with the doctor. Once a response or an event reports `null`, stop showing a number you displayed earlier.
- Keep tracking the **same `id`**. The place the patient left is a vacated place (Spec §8.3.2): the clinic's next booking may take it, and **its number goes to that new appointment** — so a number you once showed may later appear on a different `id`. Track an appointment by `id`, never by its number.
- A patient who is simply next — nobody waiting sits ahead of them — keeps their number and place exactly as before and shows them as usual. An unnumbered staff insertion that reaches the room in its turn is also `in_progress` with `queue_number: null`; render it the same way.
- Releasing the place does **not** free a seat: the appointment still counts in `booked_count` and in capacity (§7.4).

**`expected_time` only ever moves later.** It is an approximate, server-derived estimate (Scheduling Spec §12) and may be revised as the session runs — but **never to an earlier time.** Build the UI on that guarantee: a patient told 11:20 will never be told 11:05.

**An examination out of turn can push your time later — and only later.** *(Added 2026-10-05, Spec v11.)* A patient taken into the room ahead of others occupies the doctor but no place in the queue, so every appointment whose slot overlaps that consultation is moved after it. The push chains through consecutive appointments and stops at the first unclaimed position, so appointments behind an empty position keep their time; in a packed queue with no empty position it also runs through the place the patient left (which keeps reserving one consultation until someone takes it) and so reaches everyone behind — the deliberate price of never moving a time earlier. Example — 15-minute consultations, clock 09:20, the patient booked at 10:00 is taken in ahead of the patients booked at 09:30 and 09:45: those two are now shown 09:35 and 09:50, while an appointment at 10:30 behind an empty position stays at 10:30. A connected client receives the new time as the patient's own entry in `session.queue_recalculated` (`PATIENT_SSE_DOCS.md` §7.2); any other client sees it on its next fetch. **No separate push notification is sent for it.**

`expected_time` is `null` — not an error — when nothing is expected of the appointment: it is finished (`completed`, `cancelled`, `no_show`), or it is the appointment that was examined out of turn.

**No two appointments ever share the same `expected_time`.** Values are always sequential in queue order and separated by at least the clinic's consultation duration (Scheduling Spec §12.7). Do not treat two visible appointments with the same time as a valid state to render — it cannot occur.

Consequently, none of the following will pull an appointment forward: another patient cancelling, a no-show, an unfilled gap in the queue, or consultations running unusually fast. If the clinic can see a waiting patient sooner, staff do that explicitly, and it changes nobody else's number or time.

Never compute either value locally, and never sort by `expected_time` — order comes from the server.

#### `session_state` — has the doctor actually started?

*(New in Spec v5.)* Every appointment carries a `session_state` block describing its session's real operational state. **The clock is not the answer** — a session whose planned start has passed has not necessarily begun.

| Field | Notes |
|---|---|
| `doctor_started` | `true` only once a clinic employee has explicitly confirmed the doctor began examining patients (Spec §7.6). Never inferred from the time of day |
| `delay_minutes` | How late the start is, in **whole 5-minute steps**. While unstarted this grows as time passes; once started it is the frozen value carried into the session's delay |
| `message` | Server-supplied, localized patient-facing copy for the current state |

**Client rules — these matter more than most:**

1. **Never tell the patient examinations have started because the planned start time passed.** Render `doctor_started` as given. A patient who travels to the clinic on a false "the doctor is seeing patients now" has been actively misled by the app.
2. `delay_minutes` moves in steps of 5 and **only ever increases**. It reports `0` for the first four minutes past the planned start, `5` from the fifth minute, `10` from the tenth, and so on — the delay is only shown once genuinely elapsed.
3. Prefer `message` over composing your own copy, so wording stays consistent across the Flutter app and the web client.
4. Bookings are still accepted while a session is unstarted. A late doctor blocks nothing.

**Worked example.** Planned start `09:00`. At `09:00`–`09:04` the patient sees *not started, delay 0*; at `09:05` *not started, delay 5*; if staff press Start at `09:07`, the patient sees *started*, and `5` minutes — not 7 — is frozen as the session's **start floor** (Spec v9, §12.3a): the first appointment cannot begin before `09:05`, and the cascade carries lateness only to the appointments it overlaps (it is no longer added to every subsequent Expected Time). The residual is absorbed naturally by the first consultation.

**Amendment (2026-09-21, Scheduling Spec §12.2b Decision A):** before this date, an appointment's own `expected_time` stayed pinned at its nominal time throughout the pre-start wait, so the client had to combine it with `delay_minutes` above to know the true picture. That is no longer true — while unstarted, `expected_time` already reflects this same live, floored pre-start delay directly, exactly as it does once the session is started. `delay_minutes`/`doctor_started`/`message` remain the correct source for the *session's* own state and copy; only the appointment's own `expected_time` no longer needs manual combining with it. **(Superseded by Spec v9 (2026-10-05, `SCHEDULING_ALGORITHM_SPECIFICATION.md` §12.3a).)** While unstarted, `expected_time` no longer slides with the live pre-start delay for every appointment: the delay is a floor that moves only the appointments it overlaps, so an appointment whose time has not yet come keeps it. A booking made while the session is already late is shown `slot nominal + delay` at booking and keeps that time. `delay_minutes`/`doctor_started`/`message` are unchanged.

### 7.6 Get one appointment

```
GET /api/v1/patient/visits/{visit}
```

Same object shape as one `items[]` entry in §7.5. That includes the v11 case: an appointment examined out of turn is returned with `status` `in_progress` (or `completed`, which only this endpoint can return), `queue_number: null` and `expected_time: null`.

| Status | `errors.code` | Condition |
|---|---|---|
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | The appointment belongs to another patient |

### 7.7 Cancel own appointment

```
POST /api/v1/patient/visits/{visit}/cancel
```

**Purpose.** Patient-initiated cancellation, implementing Booking Policy §13 and §14.

| Field | Validation |
|---|---|
| `reason` | `nullable\|string\|max:255` |

#### Policy behaviour

- **Cancelling before the appointment day (§13)** frees the capacity; it becomes available again for advance booking.
- **Cancelling on the appointment day (§14)** does **not** reopen advance capacity. It creates an operational gap that clinic staff may use for a patient physically present at the clinic.
- Cancellation **never renumbers anyone else.** Other patients' positions and numbers are unaffected. *(Amended 2026-10-05, Spec v8: the cancelled appointment itself no longer retains its number — it becomes a record with `queue_number: null`, and the number returns to the place for its next occupant.)* This is a status change, not a deletion.
- **Cancellation advances nobody.** No other patient's `expected_time` is moved earlier as a result, whether or not the gap is filled. The same applies to a no-show (Scheduling Spec §11).
- Only an appointment in `booked` status can be cancelled by the patient. Once called, in progress, completed, or already cancelled, it returns `409`.

```json
{ "reason": "ظرف طارئ" }
```

```json
{
  "success": true, "message": "تم إلغاء الموعد.", "errors": null,
  "data": { "id": 9001, "status": "cancelled", "cancellation_reason": "ظرف طارئ",
            "cancelled_on_appointment_day": false }
}
```

| Status | `errors.code` | Condition | Client behaviour |
|---|---|---|---|
| 409 | `CANCELLATION_NOT_ALLOWED` | Not in `booked` status | Refresh the appointment and show its real state |
| 403 / 404 | `FORBIDDEN` / `NOT_FOUND` | Another patient's appointment | Generic error |
| 422 | `VALIDATION_FAILED` | `reason` too long | Field error |

### 7.8 Create a booking

```
POST /api/v1/patient/visits
```

*(New in Spec v5. Previously listed under "Deliberately absent" — booking creation was blocked pending the queue-number lifecycle, the internal ordering key, and the idempotency contract. All three are now approved.)*

**Guard:** patient token + verified phone. **Rate limit:** write tier. **`Idempotency-Key` header: required.**

#### Request

| Field | Rules |
|---|---|
| `session_visit_id` | **required**, integer. The patient chooses **one specific session** (Spec §7.7). It is never inferred from a date, a doctor, or "the next available". **Take it from §7.4**, which always returns a real id for a scheduled date — §7.3 may report `null` and must not be booked from directly |
| `attendee_name` | nullable, string, max 255. The person the appointment is for. Omit or send `null` when booking for yourself — the account's registered name is used |

#### Validation sequence

The server evaluates in this order, and stops at the first failure:

1. **Authorization** — the patient is authenticated, phone-verified, and the clinic is active and visible.
2. **Idempotency** — a replayed key returns the original result without creating anything.
3. **Session validation** — the session exists, belongs to that clinic, and is `open`.
4. **Channel determination** — per Spec §7.7. This is where a Daily attempt before the window opens is refused.
5. **Duplicate-attendee check** — an account may hold several bookings in one session, but only for **different** attendees (Spec §4.1).
6. **Capacity** — evaluated under a lock. **A patient booking that would exceed capacity is refused.**
7. **Position, queue number, Expected Time** — allocated and returned.

#### Which channel will my booking be?

Determined by the session selected and the moment of the request — **never** by who is booking:

| You selected | Result |
|---|---|
| A **future** session | `advance`, if Advance capacity remains |
| **Today**, Daily window **not yet open** | `advance` if Advance capacity remains; otherwise **refused** — you may not book Daily early |
| **Today**, Daily window **open** | `daily`, if Daily Capacity remains |
| **Today**, Daily window **closed** | Refused. Contact the clinic; staff may still add you |

> **You cannot book Daily before the window opens.** Unused Daily capacity is not held for you and is not shown as bookable. This is a firm rule (Spec invariant 16), not a temporary limitation.

#### Response — `201`

```json
{
  "success": true, "message": "تم تأكيد الحجز.", "errors": null,
  "data": {
    "id": 9001,
    "session_visit_id": 812,
    "status": "booked",
    "booking_channel": "advance",
    "attendee_name": null,
    "queue_number": 7,
    "expected_time": "2026-08-23T15:30:00+03:00",
    "booked_at": "2026-08-21T10:14:02+03:00",
    "session_state": { "doctor_started": false, "delay_minutes": 0, "message": "…" }
  }
}
```

`queue_number` and `expected_time` are **real values in this response** — there is no waiting period. See §7.5 for the situations in which `queue_number` is `null` — none of them can arise in this response, because a patient booking always takes a numbered place. *(Amended 2026-10-05, Spec v11: this sentence used to name "the one case"; §7.5 now lists three.)*

#### Errors

| Status | `errors.code` | Condition |
|---|---|---|
| 409 | `CONFLICT` | **Session is full.** No appointment was created — no provisional row, no position, no number. Patients have no capacity override |
| 409 | `CONFLICT` | Duplicate booking for the same attendee in the same session (§4.1) |
| 409 | `SESSION_NOT_ACTIVE` | Session is paused, completed, or cancelled |
| 409 | `CONFLICT` | Same `Idempotency-Key` replayed with a **different** payload |
| 422 | `VALIDATION_FAILED` | Daily attempted before the window opened; window already closed; session date in the past; field errors |
| 403 | `FORBIDDEN` | Clinic not visible to this patient |
| 404 | `NOT_FOUND` | Unknown session |

**On `409` for capacity, do not retry.** There is no confirmation flow for patients and no flag that unlocks one. Offer another session or another date.

---

## 8. Client Integration Notes

**Every documented key is always present.** Absent-vs-null is not a meaningful distinction in this API; model all optional values as nullable.

**Times and dates.** Dates are `YYYY-MM-DD`. Times of day are `HH:MM` (24-hour). Timestamps are ISO-8601 with offset. **Times of day are in the clinic's `timezone`, not the device's** — always render them against the `timezone` field, never the device locale, or a patient travelling will see the wrong hour.

**Money** is a decimal string (`"50000.00"`), not a float. Parse it as a decimal type.

**`phone_number: null` means hidden, not missing.** The clinic chose not to publish it. Hide the call action; do not show an empty field or a placeholder.

**Different notions of "can I book here?"** — do not conflate them:

| Signal | Source | Means |
|---|---|---|
| `is_available` | §6.4 | The clinic's subscription is active. `false` → not bookable at all |
| `working_hours` | §6.4 | The recurring weekly schedule. Reference information only; it does not prove a given date is open |
| `remaining_capacity` | §7.3 / §7.4 | How many more **Advance** bookings this session can take. Never Daily Capacity, never total capacity |
| `daily_booking.has_opened` | §7.4 | Whether the Daily window has opened for this session. **Once `true`, Advance booking is closed** and `remaining_capacity` is `0` |
| `accepting_bookings` | §7.3 / §7.4 | Whether this session can take an **Advance** booking right now: open, Advance capacity remaining, Daily window not yet opened. **This is the field that means "advance-bookable now"** |

### Advance capacity vs. the Daily window

These are two different gates, and a session must pass both:

1. **Advance capacity** is a *quantity* — how many Advance places are left. It shrinks as bookings are made, in either channel, because a Daily booking still consumes one of the session's total places.
2. **The Daily window** is a *deadline* — the moment Advance booking stops being possible at all. Before `opens_at` a session accepts Advance bookings; from `opens_at` onward it does not, however much quota is left, because Spec §2 defines an Advance booking as one created before that moment.

So `remaining_capacity: 0` has two possible causes, and the UI should read them differently:

- **Quota exhausted** (`daily_booking.has_opened` is `false`) — the advance places are gone; try another day.
- **Window opened** (`daily_booking.has_opened` is `true`) — advance booking has closed for the day; the remaining places are Daily, which this API does not currently quantify.

**Daily Capacity is never reported.** It is fixed when the window opens, from the Advance count held at that instant (Spec §6.1), and that historical count is not stored — so it cannot be reconstructed. Do not infer it from `max_patients − booked_count`; that is total remaining capacity, which is a staff-facing number and not what a patient can book against.

**Never render `notes` or any patient/clinic-supplied text as HTML.** These are user-controlled strings.

**Availability is never cacheable.** Capacity changes continuously and Policy §7 requires recalculation per request. Re-fetch on screen focus.

**Pagination.** Use `pagination.has_more` to drive infinite scroll rather than comparing page numbers.

**An appointment can disappear.** A System Admin may delete a clinic, a doctor or a single appointment (Scheduling Spec §11b). The appointment then simply stops appearing in `GET /patient/visits` and its detail answers `404`; patients are not notified individually. When an admin deletes an appointment ahead of yours, your `expected_time` may be recomputed **earlier** and arrives as a `session.queue_recalculated` event — treat the event as authoritative and re-render. Cancellation by the clinic is unchanged and still leaves a record.

**Errors.** Branch on `errors.code`. `message` is human-facing, localized, and may change without notice.

---

## 9. Enumerations

| Enum | Values |
|---|---|
| Appointment status | `booked`, `called`, `in_progress`, `late`, `completed`, `no_show`, `cancelled`. Only the first four are returned by §7.5; the rest can appear on a single appointment read by id (§7.6). *(Spec v11, 2026-10-05:)* an `in_progress` appointment may carry `queue_number: null` and `expected_time: null` (§7.5) |

> **Late-patient visibility — do not expose the internal term.** Internally, a late appointment (turn passed, patient present and waiting) is tracked as `deferred` — but that is a **staff-facing term** (see `STAFF_API_DOCS.md` §8.1). The Patient API represents the same state with a safe, understandable value instead, distinct from the raw internal enum: **`status: "late"`**, returned wherever a patient reads their own appointment (§7.5, §7.6). `deferred` is never sent to a patient and is rejected as a filter value with `422`. A late patient keeps their existing `queue_number` and is never automatically moved to the end of the queue, renumbered, or converted to `no_show`. The system does not automatically change their position or automatically insert them into consultation — only an explicit staff action does either (Scheduling Spec §10). *(Added 2026-10-05, Spec v11: nothing about the status set or the `deferred` → `late` remap changed. What v11 adds is that an `in_progress` appointment — one the clinic examined out of turn — may have `queue_number: null` and `expected_time: null` (§7.5); that is neither the "late" case nor "not yet assigned".)*
| Booking channel | `advance`, `daily` — classification and reporting only; it does **not** create separate queues or affect ordering (Policy §3) |
| Session status | `open`, `paused`, `completed`, `cancelled` |
| Day of week | `sunday`, `monday`, `tuesday`, `wednesday`, `thursday`, `friday`, `saturday` |
| Gender | `male`, `female` |

### Governorates

| `code` | `name_ar` | | `code` | `name_ar` |
|---|---|---|---|---|
| `Damascus` | دمشق | | `Tartus` | طرطوس |
| `Rif Dimashq` | ريف دمشق | | `Latakia` | اللاذقية |
| `Quneitra` | القنيطرة | | `Hama` | حماة |
| `Daraa` | درعا | | `Idlib` | إدلب |
| `As-Suwayda` | السويداء | | `Aleppo` | حلب |
| `Homs` | حمص | | `Raqqa` | الرقة |
| | | | `Deir ez-Zor` | دير الزور |
| | | | `Hasakah` | الحسكة |

---

## 10. Endpoint Summary

| Method | URI | Auth |
|---|---|---|
| GET | `/api/v1/governorates` | Public |
| GET | `/api/v1/specializations` | Public |
| GET | `/api/v1/doctors` | Public |
| GET | `/api/v1/doctors/{doctor}` | Public |
| GET | `/api/v1/patient/me` | Patient |
| PATCH | `/api/v1/patient/me` | Patient |
| GET | `/api/v1/patient/clinics/{clinic}/availability` | Patient |
| GET | `/api/v1/patient/clinics/{clinic}/availability/{date}` | Patient |
| GET | `/api/v1/patient/visits` | Patient |
| GET | `/api/v1/patient/visits/{visit}` | Patient |
| **POST** | **`/api/v1/patient/visits`** | **Patient — `Idempotency-Key` required (§7.8, new in v5)** |
| POST | `/api/v1/patient/visits/{visit}/cancel` | Patient |

---

## 11. Scheduling Rules — Approved, and What Remains Open

The scheduling rules are now approved in [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](./SCHEDULING_ALGORITHM_SPECIFICATION.md). The blanket block previously imposed by Booking Policy §20 is **lifted** for everything that specification settles.

### Approved and no longer blocked

| Capability | Governing rule |
|---|---|
| **`queue_number` assigned at booking creation**, its `null` cases (an unnumbered staff insertion that is still waiting; a vacated appointment, v8; an appointment examined out of turn, v11) *(amended 2026-10-05: used to read "its one remaining `null` case")*, and the exact copy shown while unassigned | Spec §5, §8.3.2, §10 |
| `expected_time`, the guarantee that it never moves earlier, and that no two appointments ever share one | Spec §12, §12.7, §13 |
| Advance distribution across the session, the fixed advance:daily ratio, and the general-case accumulator | Spec §6, §6.3.1 |
| The placement map and its stability across arrivals | Spec §6.3.2 |
| Daily Capacity and the daily-window open/close rules, including the planned-duration midpoint | Spec §6.1, §7.1, §7.2 |
| **Explicit session start, and the patient-facing "doctor has not started" state** | Spec §7.6 |
| **Pre-start delay in 5-minute floor steps** | Spec §12.3a |
| **Patient session selection and channel determination — including that a patient may not book Daily before the window opens** | Spec §7.7 |
| Live queue position, including Daily slot claims (uncapped) and staff-directed insertions (capped at 3 per gap) | Spec §8.4, §8.5 |
| Internal-key gap width, fixed at 1000 | Spec §8.2 |
| Cancellation and no-show behavior | Spec §11 |
| **Examining a patient out of turn — new in v11 (2026-10-05):** the examined appointment gives up its place and number (`in_progress` with `queue_number: null` and `expected_time: null`, same `id`); appointments whose slot overlaps the consultation are pushed later, never earlier; capacity is unchanged | Spec v11 §10, §12.2a |
| Late-patient handling — a safe patient-facing representation, distinct from the internal `deferred` term | Spec §10 |
| Session continuation past the planned end | Spec §15 |
| Capacity, over-capacity, and the patient refusal rule | Spec §18 |
| The full Idempotency-Key contract, including persistence | Spec §17 |
| **Booking creation** — request, validation sequence, responses, and errors | §7.8 of this document |

### Removed in Spec v5 — do not build against these

| Removed | Replacement |
|---|---|
| **The queue run.** Formerly "triggered by session start, independent of the Daily window's state" (old Spec §7.3) | Numbers are assigned at booking creation (§7.5, §7.8). Nothing happens to numbering at session start |
| **Scheduled / lazy queue-run execution** (old Spec §7.5) | No scheduled process exists. Session start is an explicit staff action that no scheduler performs |
| The copy *"Queue number will be assigned when the session queue starts."* | *"Queue number will be assigned when you are called."* |

### Still UNRESOLVED — do not build against these

1. The exact field name and shape for the patient-facing "late" representation (Spec §10) — the *behavior* is approved; the response schema is not yet written here.

*(The over-capacity warning-history item listed here at v5 is resolved: Spec §18.5 approves that no warning history is stored. It never affected any patient-facing contract. **No scheduling rule remains UNRESOLVED** as of Spec v6 §20.4.)*

**Postponement is now specified** (Spec §11a). It is a **staff-only** operation — there is no patient-facing postpone action, and none is planned. A patient's own action remains cancellation (§7.7). A patient whose appointment is postponed by the clinic will see their `expected_time` move **later**, never earlier; a postponed patient **always receives a new `queue_number`**, a same-day postponement and a move to a different day alike. *(Corrected 2026-10-05: this sentence used to say the number is unchanged for a same-day postponement. That contradicted Scheduling Spec v6.2/v8 and the implementation: the original appointment is cancelled in place and gives up its number, a new appointment takes the new position and is numbered by the normal rules for it, and no other patient is ever renumbered. `PATIENT_SSE_DOCS.md` §7.1 states the same.)*

*(The two items listed here in v2–v4 — the general-case distribution accumulator and the internal-key gap width — were approved in Spec §6.3.1 and §8.2 respectively and have been removed from this list. They were stale.)*

### Endpoint status

**Booking creation is documented and unblocked** (§7.8). **Rescheduling is not a patient capability at all** — postponement is staff-only and fully contracted on the staff side (`STAFF_API_DOCS.md` §7.7); a patient's own action remains cancellation. The persistence supporting the nullable `queue_number` state, the internal ordering key, and idempotency-key storage is specified in Spec §20 and is no longer deferred.

**For client developers:** the rules above are stable and safe to design against — in particular, build on the guarantee that `expected_time` never moves earlier, that an assigned `queue_number` is never replaced by a different one (it is withdrawn only for a vacated appointment, Spec v8, or an appointment examined out of turn, Spec v11 — §7.5), and that `doctor_started` — never the clock — is the only signal that examinations have begun.

---

## 13. Real-Time Updates (SSE)

Patients can receive live updates for their own appointments — status changes, cancellations,
and Expected Time recalculation — without polling, over Server-Sent Events. This is documented
as its own contract, separate from this REST document, in
[`PATIENT_SSE_DOCS.md`](./PATIENT_SSE_DOCS.md). REST remains the source of truth; the SSE
stream is a notification channel only.

---

## 14. Change Log

| Version | Date | Change |
|---|---|---|
| **v14** | **2026-10-06** | **Admin deletion (Scheduling Spec v14, §11b).** An appointment, or a whole clinic or doctor, can be deleted by a System Admin from the admin panel. A deleted appointment no longer appears in the patient's list; when it sat in a live queue, the `expected_time` of those behind it may recompute earlier (announced through the existing queue-recalculated event). No endpoint, field or error code changes. |
| **v11** | **2026-10-05** | **An appointment examined out of turn gives up its number (Scheduling Spec v11, §10, §12.2a).** When clinic staff take a waiting appointment into the room ahead of others who are still waiting, that appointment — the **same** `id`, no replacement — becomes `in_progress` with **`queue_number: null`** and **`expected_time: null`**, and stays number-less for life (also once `completed`). This is an explicit exception to "active appointments never lose or change their number"; §7.5's "`null` in one case" is rewritten as three situations (unnumbered staff insertion — waiting only; vacated; examined out of turn), told apart by `status`. Patients whose slot overlaps the consultation have their `expected_time` pushed **later, never earlier**, delivered as their own entry in `session.queue_recalculated`; no separate push notification. **No endpoint, field, status value or error code was added or changed** — on the wire this is non-breaking, but a client that treats every `null` `queue_number` as "assigned when you are called", or assumes an active appointment always has a number, will mis-render it (§7.5 states the status-based rule). **Documentation corrections in the same pass:** §11 no longer says a same-day postponement leaves `queue_number` unchanged (a postponed patient always receives a new number, Spec v6.2/v8), and §7.8, §9 and §11 were reworded to match. Backend deploy: run migration `2026_10_05_000002_add_place_released_at_to_visits_table`; nothing to change in clients' requests. |
| **v9** | **2026-10-05** | **Promised times and the start floor (Scheduling Spec v9, §12.3a).** An appointment's `expected_time` no longer slides with the session's pre-start delay before its time has come; a booking made while the doctor is late keeps the time it was shown (`slot nominal + delay`). **No endpoint, field or error code changed**; `session_state.delay_minutes` is unchanged. No data migration: appointments already stored are shown from their slot time under the new rules (some may read earlier than before at deployment, accepted). |
| **v8** | **2026-10-05** | **Vacated places (Scheduling Spec v8).** A cancelled, no-show or postponed-away appointment no longer retains its `queue_number`: it is `null` in every response, and the number goes to the place's next occupant (§7.5, §7.6 cancellation). Active appointments are unaffected — a patient is still never shown a number that is later replaced. Additive: clients already tolerate `null`. |
| v1 draft | 2026-08-21 | Initial contract. Discovery consolidated into `GET /api/v1/doctors/{doctor}`; standard envelope introduced for all `/api/v1` endpoints; booking creation deferred under Policy §20 |
| v2 draft | 2026-08-22 | Aligned to the approved Scheduling Algorithm specification. `daily_booking_opening_time` documented as clinic-configured and possibly one day before the session; `accepting_bookings` now reflects the daily-window close (midpoint / staff stop / Daily Capacity). Availability capacity restated against Daily Capacity (`max_patients − advance booked at window-open`). `queue_number` (nullable until assigned) and `expected_time` (never moves earlier) both documented. Cancellation and no-show clarified to advance nobody. `deferred` defined as *late*. `Idempotency-Key` added; booking cutoff explicitly dropped. §11 rewritten from a governance block to an approved-rules summary. **No schema changes specified.** |
| v3 draft | 2026-08-22 | **The internal `deferred` term is no longer exposed to patients** — the status enum now documents a distinct, safe patient-facing representation instead (superseding v2's direct exposure). **Queue run corrected to session start**, independent of the Daily window's state. `queue_number`-unassigned copy set to the exact approved text. `expected_time` documented as never shared between two appointments. Idempotency-Key contract fully specified (24-hour retention, same/different-payload behavior). §11's UNRESOLVED list narrowed accordingly. |
| **v6.2 draft** | **2026-08-26** | **Sessions are materialized on demand, so §7.4 always returns a real `session_visit_id`.** A `SessionVisit` is generated from its weekly template the first time the concrete day is needed, and nothing pre-generates a calendar — so a scheduled future day previously reported `session_visit_id: null` and could not be booked, since §7.8 requires the id. **§7.4 now generates the session for the date asked about** and always returns an integer id; repeat calls return the same id and create nothing. **§7.3 is deliberately left virtual** and may still report `null`: it scans up to 180 days to find the nearest bookable ones, and generating there would create a row for every templated day in the horizon just because someone browsed. The booking flow is therefore: list days (§7.3) → open one date (§7.4) → book the id it returns (§7.8). §7.8's request is unchanged — `session_visit_id` stays a required integer. Generation snapshots the session's capacity, Advance quota and consultation duration, so a later clinic or template edit never reaches a day already generated. No endpoint, request shape or error code changed. |
| **v6.1 draft** | **2026-08-26** | **API surface wired to the implemented scheduling rules; no rule changed.** §7.5/§7.6 now return a **real `queue_number`** (Spec §5) and a **real `expected_time`** (§12) instead of `null`; `expected_time` is `null` only for an appointment with no ordering key, and `queue_number` only in §8.5's insertion case, which already had its approved copy. §7.4's `daily_booking` block now reports **`closes_at`** — the planned-duration midpoint (§7.2) — and **`is_open_now`** as a real boolean, with `undetermined` consequently always empty; `closes_at` is `null` only when Daily booking is disabled, since a window that does not exist has no closing moment. §7.2's second close trigger, staff stopping intake, is documented as one that **cannot currently fire**: MedLink has no field, control or endpoint for it, so it is absent rather than unknown. No endpoint, request shape or error code changed. |
| **v6.3 implemented** | **2026-09-23** | **Implemented §7.5 `session_state`** on the shared patient appointment resource used by both the web and Flutter surfaces. `doctor_started` is derived only from `actual_started_at`; `delay_minutes` uses the approved five-minute pre-start floor and the frozen started-session delay; `message` is localized server copy. The field is additive and does not change existing fields or errors. |
| **v5 draft** | **2026-08-25** | **Aligned to Scheduling Spec v5 — breaking.** **`queue_number` is now assigned at booking creation** and returned in the booking response; the *queue run* is removed entirely, and the old "assigned at session start, `null` until then" behaviour is withdrawn (§7.5). Unassigned copy changed to *"Queue number will be assigned when you are called."* — `null` now arises only for a staff insertion between two numbered appointments. **New §7.8, `POST /api/v1/patient/visits`** — booking creation, previously deferred: request, ordered validation sequence, channel-determination table, `201` shape, and the full error matrix; a capacity `409` creates nothing and offers no override, since patients have no confirmation path. **New `session_state` block** (§7.5): `doctor_started`, `delay_minutes`, `message` — clients must never infer that examinations began from the clock, only from `doctor_started`. Pre-start delay documented in 5-minute floor steps with the `09:00`/`09:07` → `5` reference case. **§7.4's `closes_at` and `is_open_now` are no longer `null`** — all three of Spec §7.2's close triggers are settled, and the stale "§20 item 8 is UNRESOLVED" citation is removed (§20 has no item 8; the midpoint uses the *planned* duration). Documented that Daily capacity is never exposed before the window opens and is never reserved for the patient. **§11 rewritten**: the two stale UNRESOLVED items (general-case accumulator, internal-key gap width) removed — both were approved in Spec §6.3.1 and §8.2 — and a "Removed in Spec v5" table added so clients built against v2–v4 can see what changed. |
| v4 draft | 2026-08-22 | **`remaining_capacity` now means remaining Advance-booking capacity only** on §7.3 and §7.4 — never Daily Capacity, never total capacity — and the responses carry `capacity_basis: "advance"` to say so. §7.3 returns only days that can still take an Advance booking, skipping unscheduled days, days out of Advance quota, and sessions whose Daily window has already opened. §7.4 adds a per-session `daily_booking` block (`enabled`, `opens_at`, `has_opened`), with `closes_at` and `is_open_now` reported as **undetermined** because Spec §7.2's three close conditions are unresolved or unpersisted; §7.4 answers "is today's Daily window open", so **no separate daily-availability endpoint was created**. §7.5 now returns **active appointments only** (`booked`, `called`, `in_progress`, `late`); history statuses are excluded and rejected as filter values. The internal `deferred` term is mapped to the patient-facing `late` everywhere. |

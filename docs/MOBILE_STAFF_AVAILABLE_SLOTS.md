# Mobile Staff App — Choosing From Available Slots (Delta Document)

**Status: IMPLEMENTED on the backend (2026-10-06), awaiting deployment.** The contract below is the one `AVAILABLE_SLOTS_PLAN.md` specifies and `STAFF_API_DOCS.md` §7.9a documents (Spec v12). Do not ship the app against it until the backend deployment is announced; an app that finds the endpoint missing (`404`/`405`) falls back to today's form (§3). **Date:** 2026-10-06 (revised the same day) · **Audience:** Flutter clinic-staff app developers · **Web counterpart:** the add-patient screen of the Blade dashboard (same endpoint, same rules).

Related: [`AVAILABLE_SLOTS_PLAN.md`](./AVAILABLE_SLOTS_PLAN.md) (design and rules) · [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) §7.9 (adding an appointment) · [`MOBILE_STAFF_API_SSE_CHANGES.md`](./MOBILE_STAFF_API_SSE_CHANGES.md) (previous delta, v11).

---

## 1. What changes, in one paragraph

On the "add an appointment" screen the secretary today either leaves the time empty (the server silently takes the first free place) or types a clock time. A new read endpoint, `GET /api/v1/staff/sessions/{sessionVisit}/available-slots`, returns the **times a booking can take right now**: the first empty slot of the day, every place left vacant by a cancelled, no-show, postponed or "examined now" out-of-turn appointment, and the end of the queue. The booking request `POST /api/v1/staff/sessions/{sessionVisit}/visits` gains one optional field, `slot_key`, that names one of those times. **Typing an exact time still works as before, and so does sending neither.** The screen shows **times only** — it never explains why a time is available.

## 2. Is this required?

**No — it is additive.** An app build that ignores it keeps working exactly as today: no existing field, status code, error code or event changed meaning. Adopting it gives the secretary the list; it is the recommended path because the web dashboard will offer it.

## 3. The new endpoint

```
GET /api/v1/staff/sessions/{sessionVisit}/available-slots
Authorization: Bearer <staff token>
```

Both roles, own clinic only (the same ability that lets the user add an appointment). No query parameters. Read-only; safe to call repeatedly.

### Response `200` (`data`)

```json
{
  "session_id": 812,
  "generated_at": "2026-10-06T09:20:00+03:00",
  "default_slot_key": 5000,
  "slots": [
    { "slot_key": 5000, "time": "2026-10-06T09:40:00+03:00" },
    { "slot_key": 7000, "time": "2026-10-06T10:00:00+03:00" },
    { "slot_key": 9000, "time": "2026-10-06T10:20:00+03:00" }
  ]
}
```

| Field | Type | Meaning |
|---|---|---|
| `session_id` | int | The session the list belongs to. |
| `generated_at` | ISO 8601 | When the server computed it. The list is a snapshot. |
| `default_slot_key` | int | The earliest entry. Preselect it. Always present, always one of `slots`. |
| `slots[].slot_key` | int | Send it back as `slot_key` to take this place. Treat it as an **opaque integer**: never display it, never derive a time or an order from it, never reuse it for another session or after a refresh. |
| `slots[].time` | ISO 8601 | The **Expected Time** the appointment would be published at, in the clinic's offset. An estimate that can only move **later**, never earlier. Caption the list «الوقت المتوقع» once; do not caption each row. |

`slots` is in **queue order** (the server's order; do not re-sort). It contains no patient data and **no explanation**: there is no label, reason, queue number or "extra" flag, and the app must not try to infer one. The server decides which places qualify and does not say why.

### What is in the list

Three groups, merged, each place once: the **first empty slot** (the first place nobody has booked), **every vacated place** still ahead, and the **end of the queue**. Other free places in the middle of the day are not listed; they remain reachable by typing their time.

Which places qualify is decided on the server: for a booking on a **future day** that will be Advance, only places an Advance booking may take; **on the current day every remaining place is offered**. Do not try to fill or filter the list on the client.

### Errors

| Status | `errors.code` | When |
|---|---|---|
| 401 | `UNAUTHENTICATED` | No or invalid token (a patient token included). |
| 403 | `FORBIDDEN` | Another clinic's session. |
| 404 | `NOT_FOUND` | Unknown session. |
| 409 | `SESSION_NOT_ACTIVE` | The session is not accepting bookings — paused, completed or cancelled (the same answer booking gives). Show "no booking now"; do not show an empty list. |
| 422 | `VALIDATION_FAILED` | The session's date is in the past. |

If the endpoint answers `404`/`405` because the backend does not have the feature yet, **hide the list and fall back to today's form.**

## 4. The changed booking request

```
POST /api/v1/staff/sessions/{sessionVisit}/visits      (Idempotency-Key required, unchanged)
```

| Field | Change |
|---|---|
| `slot_key` | **New, optional**, integer ≥ 1. The `slot_key` of a place from the latest list. |
| `requested_time` | Unchanged. **`slot_key` and `requested_time` are mutually exclusive** — sending both ⇒ `422 VALIDATION_FAILED`. |
| everything else | Unchanged: `phone`, `attendee_name`, `confirm_over_capacity`, `confirm_schedule_drift`, `confirmed_placement_time`, `confirm_advance_quota`. |

Success is the same `201` with the same body. For a booking made with `slot_key` the response carries the **real** `queue_number` (`null` ⇒ "assigned when called"), `internal_queue_number` and `expected_time` — show those, not the list's.

### New error

| Status | `errors.code` | Meaning | What to do |
|---|---|---|---|
| 409 | `SLOT_NO_LONGER_AVAILABLE` | The place was taken by someone else, or its time has passed, between the list and the request. **Nothing was created.** | Show the server `message`, **re-fetch the list**, keep the form's patient fields, let the employee choose again. This is not a dead end, and not a reason to retry with the same `slot_key`. |

### Confirmations that still apply (unchanged shapes, unchanged dialogs)

- `409 OVER_CAPACITY_CONFIRMATION_REQUIRED` — a place released by "Examine now" out of turn frees no seat, so booking it can still ask. Show the server's figures; never auto-retry.
- `409 ADVANCE_QUOTA_CONFIRMATION_REQUIRED`.
- `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` — with a chosen place it can carry **`outside_advance_window`** (an Advance booking starting at or after the planned end) and **`extra_appointment_on_duty`** (the chosen time is an extra appointment after the last one; this is how the employee learns it, since the list does not say). Show the server `message`, which is written in clinic language. `placed_after_overlap` and `moved_to_next_available` are **only for a typed time**.

Retry the **same request body plus the confirmation flag** (and `confirmed_placement_time` for the drift confirmation), exactly as for typed times.

## 5. Client rules checklist

1. **Fetch the list when the screen has a session**, and again on: date change, after every successful booking, on `SLOT_NO_LONGER_AVAILABLE`, when the app returns to the foreground, and — if the screen already holds the SSE stream — on `visit.changed`, `session.queue_recalculated` and `session.lifecycle_changed`. No new SSE event exists; SSE stays a hint to refresh.
2. **Preselect `default_slot_key`.** The common case must remain one tap.
3. **Selection is exclusive.** Choosing an entry clears any typed time; typing a time clears the selection. Send `slot_key` **or** `requested_time`, never both.
4. **Keep the list in memory only**, per session. Never cache it across dates or app restarts. Drop an entry whose `time` is already past (it can only be rejected) and refresh.
5. **Do not compute times, numbers or availability locally.** Everything shown comes from the server; the list is a snapshot, not a reservation — nothing is held for the user, and another employee or a patient can take the place.
6. **Show times only.** No chip, subtitle, icon or reason on a row; never show `slot_key`. After the booking, the confirmation message reports the real `queue_number`, or "assigned when called" when it is `null` — never a placeholder, never the array index.
7. **Treat `409 SLOT_NO_LONGER_AVAILABLE` as a normal outcome**, not an error toast with a dead end. Do not loop: refresh once, show the new list, wait for the employee.
8. **Idempotency.** One key per logical attempt. Reuse it for a retry or a confirmation of the **same** payload; **generate a new one whenever the patient, the name, the selected place or the typed time changes**, and after every success. A key reused with a different `slot_key` is answered `409 CONFLICT`.
9. **Do not pre-gate on capacity.** Show the list even when the session is at capacity; the server asks for the over-capacity confirmation when it matters.
10. **Times are in the clinic's timezone** (the ISO offset the server sends); format as the other staff screens do.
11. **Do not use this list for patients.** It is a staff endpoint; the patient app has no equivalent and gets no change.

## 6. Suggested UI and copy (matches the web dashboard)

A radio list under «الأوقات المتاحة» showing **only the times**, the default preselected, one caption «الوقت المتوقع» above the list, and a «تحديد وقت آخر» link that reveals the existing time picker.

| Element | Arabic |
|---|---|
| Title | الأوقات المتاحة |
| Caption (once) | الوقت المتوقع |
| Manual link | تحديد وقت آخر |
| Stale (server `message` is authoritative) | لم يعد هذا الموعد متاحاً. حُدّثت القائمة، اختر وقتاً آخر. |
| Summary before submit | سيُضاف إلى {التاريخ} الساعة {الوقت} |
| Number after submit | الرقم 5 · or · وسيحصل على رقمه عند المناداة |

## 7. Unchanged

- The queue listing, `examine-now`, pause/resume, postponement, cancellation, identity correction, notifications and every SSE payload.
- The automatic placement when neither field is sent.
- The patient app and the patient API.
- Auth: both roles have identical privileges; no role-specific client logic.
- No new push notification.

## 8. Backend deployment notes (for coordination)

No migration, no configuration. The backend ships first; the app build adopts the list afterwards and may be released at its own pace. A build without the feature is unaffected.

## 9. Golden scenarios (shared parity test pack)

Web and mobile are tested against these. The values are derived from the specification arithmetic; **the backend test pack added with the feature is the authority** and these will be re-confirmed against it before release.

**Reference session.** Today, 09:00–12:00, consultation duration 10 minutes, `max_patients` 18, Advance quota 0 (every place is Daily-labelled), session started on time at 09:00, no pause, **clock 09:20**, Daily window open. Queue: p1 `completed` (ended 09:09) · p2 `cancelled` · p3 `in_progress` (started 09:20, the current patient) · p4 `booked` · p5 `cancelled` · p6 `booked` · p7 **never booked** · p8 `booked` · p9–p18 never booked. Internal keys are `n × 1000`. Published times: p3 09:20, p4 09:30, p6 09:50, p8 10:10.

| # | Scenario | Action | Expected |
|---|---|---|---|
| G1 | **The list** | `GET …/available-slots` at 09:20 | `default_slot_key: 5000`. Three entries, each only `slot_key` and `time`: **5000 → 09:40** (the vacated place), **7000 → 10:00** (the first empty slot), **9000 → 10:20** (the end of the queue). p2's place (09:10) is not listed: its time has passed. Positions 10–18 are not listed: they are neither the first empty slot nor the end of the queue. |
| G2 | **Default equals automatic** | `POST …/visits` with neither `slot_key` nor `requested_time` | `201`; `queue_number 5`, `internal_queue_number 5000`, `expected_time 09:40` — the G1 default. |
| G3 | **Choose the vacated place** | `POST` with `slot_key: 5000` | `201`; `queue_number 5`, `internal_queue_number 5000`, `expected_time 09:40`. Nobody else's number, key or time changes. |
| G4 | **Choose the first empty slot** | `POST` with `slot_key: 7000` | `201`; `queue_number 7`, `internal_queue_number 7000`, `expected_time 10:00`. p8 stays at 10:10. |
| G5 | **Choose the end of the queue** | `POST` with `slot_key: 9000` | `201`; `queue_number 9`, `internal_queue_number 9000`, `expected_time 10:20`. |
| G6 | **Stale: taken meanwhile** | Fetch the list (G1). A patient books automatically and gets 5000. Then staff `POST` `slot_key: 5000` | `409 SLOT_NO_LONGER_AVAILABLE`; nothing created. A new list: `default_slot_key 7000`, entries **7000 → 10:00** and **9000 → 10:20**. |
| G7 | **Stale: elapsed** | `POST` a `slot_key` whose place's **current** published time has passed (read it from a fresh list: a vacated place's time can still move later while the room is overrunning, so a listed time is not a deadline) | `409 SLOT_NO_LONGER_AVAILABLE`; nothing created; the next list no longer contains the place. |
| G8 | **Exclusive fields** | `POST` with both `slot_key: 9000` and `requested_time: "10:20"` | `422 VALIDATION_FAILED`; nothing created. |
| G9 | **Typed time unchanged** | `POST` with `requested_time: "10:00"` | Behaves as before this feature: located on the unclaimed place 7 (free time between p6 and p8) — `queue_number 7`, `expected_time 10:00`. |
| G10 | **Idempotency** | Repeat the G5 request with the same `Idempotency-Key` and body; then the same key with `slot_key: 5000` | First repeat: the original booking (same `id`). Second: `409 CONFLICT`. |
| G11 | **Released place** | Take **v11's reference queue** (`MOBILE_STAFF_API_SSE_CHANGES.md` §12) and perform its **S2** ("Examine now" on p5 while p3 and p4 wait ahead); fetch the list | The released place is offered and is the default: `slot_key 5000`, `time 10:05` — the very outcome of that document's **S4** (`queue_number 5`). The examined patient keeps no number. |
| G12 | **Unnumbered place** | A gap insertion (typed time between p3 and p4) is cancelled; fetch the list | Its place is offered as a time like any other. Booking it answers `201` with `queue_number: null` ("assigned when called") and does not use up the 3-per-gap cap. |
| G13 | **Extra appointment** | Every regular position is claimed or past; the list's last entry is the end of the queue; `POST` it | `409 SCHEDULE_DRIFT_CONFIRMATION_REQUIRED` with `adjustments ["extra_appointment_on_duty"]` and a `placement_time`; the same request with `confirm_schedule_drift: true` and `confirmed_placement_time` ⇒ `201`. |
| G14 | **Capacity** | A session already at `max_patients`; `POST` with a listed `slot_key` | `409 OVER_CAPACITY_CONFIRMATION_REQUIRED`; retried with `confirm_over_capacity: true` ⇒ `201` with `is_over_capacity: true`. |
| G15 | **Future Advance day** | A future day; fetch the list | Only places an Advance booking may take are offered; a Daily-labelled position is not (typing its time still works). The booking is `advance`, never forced to Daily. |
| G16 | **Today offers every remaining place** | The reference session, but with an Advance quota above 0 so some positions are Advance-labelled | Every remaining free or vacated place may appear, whatever its map label. The booking's `booking_channel` follows the Daily window (`advance` before it opens, `daily` after), never the list. |
| G17 | **Security** | Another clinic's session; a patient token; no token | `403`; `401`; `401`. A `slot_key` belonging to another session is never honoured. The payload contains exactly `slot_key` and `time` per entry. |

## 10. Pointers

- Rules, rationale and the full impact analysis: [`AVAILABLE_SLOTS_PLAN.md`](./AVAILABLE_SLOTS_PLAN.md).
- Existing booking contract (placement, confirmations, errors): [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) §7.9.
- Events: [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md) §7 — unchanged.

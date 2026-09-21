# MedLink — Clinic Staff Real-Time Updates (SSE) Documentation

**Status:** Draft contract for review · **Version:** v1 · **Audience:** Flutter mobile developers and Blade/JS web developers

---

## 1. Purpose and Scope

This document is the complete contract for **clinic-staff-facing** real-time updates delivered
over Server-Sent Events (SSE). It covers how a clinic's staff dashboard (doctor or secretary)
learns — without polling — about any change to that clinic's queue: a patient booking, a status
change made by another staff member or by a patient themselves, a session lifecycle action
(start/pause/resume/completion/day cancellation), or an Expected Time recalculation affecting
the queue.

This is a companion to [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md), not a replacement for it.
Every field an SSE event carries also exists on that document's REST endpoints, and REST
remains the only source of truth — see §8.

Patient real-time updates are documented separately in
[`PATIENT_SSE_DOCS.md`](./PATIENT_SSE_DOCS.md).

> **SSE is a notification channel, not a data channel.** A client must never treat an event
> payload as more authoritative than the REST response it mirrors, and must never derive queue
> order, capacity, or Expected Time logic from it — the server remains the sole authority
> (`STAFF_API_DOCS.md` §1).

### Related documents

| Document | Covers |
|---|---|
| [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md) | Clinic staff REST API contract — the source of truth this stream only notifies about |
| [`PATIENT_SSE_DOCS.md`](./PATIENT_SSE_DOCS.md) | Patient real-time updates |
| [`ARCHITECTURE.md`](./ARCHITECTURE.md) | System architecture |

---

## 2. Architecture Summary

Domain Services (booking creation, appointment status changes, session lifecycle actions)
dispatch a Laravel event after their database transaction commits. A listener publishes that
event to Redis. A dedicated SSE controller subscribes to the Redis channel scoped to the
authenticated staff member's own clinic and streams matching events to the open connection as
they arrive.

**A database commit is not the only trigger.** *(Added 2026-09-20.)* Two Expected-Time-adjacent
values are, by design, computed on read and never written while they accrue: the pre-start
delay (§7.4 here; `SessionVisitResource`'s `delay_minutes`) and the cascading model's live
in-progress-overrun term. Neither causes a commit, so neither has a mutation to hang an event
off. A scheduled per-minute sweep (`sessions:broadcast-live-delay-ticks`) recomputes both and
dispatches an event whenever one has actually changed since the last sweep: the new
`session.delay_ticked` (§7.4) for the pre-start case, and the existing `session.queue_recalculated`
(§7.3) for the in-progress-overrun case — reusing the identical derivation and, for the latter,
the identical event a real mutation already produces.

There is no Laravel Echo, no WebSocket, and no Pusher/Reverb involved — the stream is plain
`text/event-stream` over HTTP, authenticated with a short-lived ticket (§4) rather than a
broadcast channel handshake, because browser `EventSource` cannot send an `Authorization`
header.

---

## 3. Base URL

Base path for everything in this document: **`/api/v1/staff`**. All responses other than the
event stream itself use the standard envelope defined in `STAFF_API_DOCS.md` §2.

---

## 4. Authentication Model

The staff member's normal Sanctum access token (`Authorization: Bearer ...`) cannot be attached
to an `EventSource` connection — browsers give that API no way to set custom headers, and a
long-lived token must never be placed in a URL or query string where it can end up in logs,
browser history, or a proxy's access log.

Instead, the client exchanges its existing, already-authenticated session for a **single-use,
short-lived ticket**, and opens the stream with that ticket in the query string instead of the
real token:

1. Client calls `POST /api/v1/staff/events/ticket` with its normal `Authorization: Bearer`
   header (§5.1).
2. Server mints an opaque, random ticket bound to that staff member and their `clinic_id`
   (read from the authenticated `ClinicStaff` record, never client-supplied), valid for
   **60 seconds**, and returns it.
3. Client immediately opens `GET /api/v1/staff/events?ticket=...` (§5.2).
4. The server validates the ticket, **consumes it (deletes it on first use)**, and only then
   begins streaming. A ticket can open exactly one connection — a second attempt with the same
   ticket is rejected, even within the 60-second window.
5. When the stream later closes (§9) and the client needs to reconnect, it must mint a **new**
   ticket — a ticket is never reusable across reconnects.

---

## 5. Endpoints

### 5.1 Mint a stream ticket

`POST /api/v1/staff/events/ticket`

Requires `Authorization: Bearer <staff access token>`, same as any other staff endpoint.

**Success — `200`**

```json
{
  "success": true,
  "message": null,
  "data": {
    "ticket": "5f2c1a...c93e",
    "expires_in": 60
  },
  "errors": null
}
```

`expires_in` is seconds. Open the stream well before it elapses — there is no grace period.

**Errors**

| Status | Code | When |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Missing, expired, invalid, or revoked access token — same handling as every other staff endpoint (`STAFF_API_DOCS.md` §3) |

### 5.2 Open the event stream

`GET /api/v1/staff/events?ticket={ticket}`

This endpoint is **not** behind the `Authorization: Bearer` middleware — the query-string
ticket from §5.1 is the only credential it accepts. It is a separate authentication path,
deliberately, because `EventSource` cannot send headers.

**Success**

`200`, `Content-Type: text/event-stream`. The connection stays open; see §9 for heartbeat and
lifetime behavior, and §7 for the events it may deliver.

**Errors**

The same standard JSON envelope used everywhere else is returned — **not** a bare status with
an empty body — so a client can inspect it exactly like any other failed request:

| Status | Code | When |
|---|---|---|
| 401 | `INVALID_TICKET` | `ticket` missing, unknown, expired, or already used |

```json
{
  "success": false,
  "message": "...",
  "data": null,
  "errors": {
    "code": "INVALID_TICKET",
    "details": null
  }
}
```

On this error, mint a new ticket (§5.1) and retry — do not retry the stream request with the
same ticket.

---

## 6. Channel Scope

A staff member's stream delivers events for **their own clinic only**, determined server-side
from the authenticated `ClinicStaff`'s `clinic_id` at ticket-mint time — there is no parameter
to widen or change the scope, and events belonging to any other clinic are never sent on this
channel, regardless of what a client requests. Both roles (`doctor`, `secretary`) receive the
same event set — role does not narrow this stream, matching the REST API's authorization model
(`STAFF_API_DOCS.md` §1, §3).

---

## 7. Events

Every event is delivered as a standard SSE `data:` line containing one JSON object. The `event`
field inside that JSON identifies the event type (in addition to, or instead of, an SSE
`event:` line, depending on implementation — treat the JSON `event` field as authoritative).

### 7.1 `visit.changed`

Fired for any appointment in the clinic that is booked, has a status transition, or is
cancelled — whether the change was made by a patient or by a staff member (including a
different staff member than the one connected).

```json
{
  "event": "visit.changed",
  "change_type": "status_changed",
  "visit_id": 4821,
  "clinic_id": 12,
  "patient_id": 901,
  "session_id": 355,
  "status": "in_progress",
  "queue_number": 14,
  "expected_time": "2026-08-26T10:35:00+03:00",
  "actor": { "type": "staff", "id": 7 },
  "occurred_at": "2026-08-26T10:12:41+03:00"
}
```

| Field | Notes |
|---|---|
| `change_type` | `booked`, `status_changed`, `cancelled`, or `postponed` |
| `status` | Uses the **raw internal status set**, matching `StaffVisitResource` (`STAFF_API_DOCS.md`) — includes `deferred` as-is; unlike the patient stream, this is never remapped |
| `queue_number` | May be absent/`null` if not yet assigned — same unassigned case as the REST contract |
| `expected_time` | Same derivation as the REST contract; only ever moves later, never earlier |
| `actor` | Who made the change — `patient` or `staff` (with the acting staff member's id) |

**`postponed`** is emitted once per affected appointment when staff postpone (`STAFF_API_DOCS.md` §7.7),
followed by a single `session.queue_recalculated` for any patient who was *not* postponed but whose
`expected_time` shifted.

A postponement never moves an appointment: the original is cancelled in place and a new one is created.
So **every** postponement surfaces as a pair — `postponed` on the original, then `booked` on the new
appointment. Same-day, both arrive on this session's stream; different-day, the `booked` event arrives on
the target session's. Do not expect one appointment to change its position or its session: follow the new
`visit_id`.

`actor` is present on this event as it is on every other. That is transport metadata for the client and
does not contradict Spec §19: **nothing about who postponed is persisted.**

### 7.2 `session.lifecycle_changed`

Fired when a session moves through a lifecycle transition.

```json
{
  "event": "session.lifecycle_changed",
  "transition": "started",
  "session_id": 355,
  "clinic_id": 12,
  "actual_started_at": "2026-08-26T09:07:00+03:00",
  "occurred_at": "2026-08-26T09:07:00+03:00"
}
```

`transition` is one of `started`, `paused`, `resumed`, `completed`, `cancelled` (the last being
a full day cancellation). `actual_started_at` is present only for the `started` transition; the
other transitions carry only `transition`, `session_id`, `clinic_id`, and `occurred_at`.

A `cancelled` transition means every non-terminal appointment in the session was cancelled as a
side effect — refetch the session's visit list (`STAFF_API_DOCS.md` §7.3) rather than expecting
a `visit.changed` event per affected appointment.

### 7.3 `session.queue_recalculated`

Fired when a mutation (a booking, a status change, or a session lifecycle action) causes one or
more appointments' Expected Time to be recalculated. Only the appointments whose Expected Time
actually changed are included — not every appointment in the session.

```json
{
  "event": "session.queue_recalculated",
  "session_id": 355,
  "clinic_id": 12,
  "changes": [
    { "visit_id": 4822, "patient_id": 902, "expected_time": "2026-08-26T10:40:00+03:00" }
  ],
  "occurred_at": "2026-08-26T10:12:41+03:00"
}
```

On the staff channel, `changes` may contain multiple entries — every appointment in the session
whose Expected Time shifted as a result of the triggering mutation.

**Also fired by the periodic live-delay tick.** *(Added 2026-09-20.)* When a currently
in-progress consultation keeps running past its assumed end, every later appointment's
`expected_time` keeps moving purely with the passage of time — no mutation causes it. A
per-minute sweep (`sessions:broadcast-live-delay-ticks`) recomputes it and fires this identical
event when it does, using the same derivation and the same payload shape as a mutation would.
A client cannot tell, and does not need to, which trigger caused a given occurrence.

### 7.4 `session.delay_ticked`

*(New 2026-09-20.)* Fired by the periodic live-delay sweep (§2) when a session's **pre-start
delay** (Spec §12.3a — the doctor has not yet started, and the Planned Start has passed) crosses
into a new five-minute step. This is the same value `SessionVisitResource`'s `delay_minutes`
reports while the session is unstarted (`STAFF_API_DOCS.md` §7.1).

```json
{
  "event": "session.delay_ticked",
  "session_id": 355,
  "clinic_id": 12,
  "delay_minutes": 10,
  "occurred_at": "2026-08-26T09:11:00+03:00"
}
```

**Staff-channel only — there is no patient-facing equivalent**, exactly as
`session.lifecycle_changed` (§7.2): no field in the Patient API exposes a session-level delay
indicator today, only a patient's own `expected_time`. A change that actually moves a patient's
own `expected_time` — the in-progress-overrun case — reaches them as `session.queue_recalculated`
instead (§7.3), which is what a patient actually cares about.

**Amendment (2026-09-21, Scheduling Spec §12.2b Decision A) — known gap, not yet closed.**
Since this date, the pre-start delay this event carries is *also* a live input to every
appointment's own `expected_time` while the session is unstarted (previously it affected only
this session-level figure). The paragraph above ("a change that actually moves a patient's own
`expected_time`... reaches them as `session.queue_recalculated`") is therefore no longer fully
accurate for the pre-start case: `tickPreStartDelays()` (the sweep behind this event) was **not**
updated to also call `queueMayHaveShifted()`, so a pre-start `expected_time` change is not yet
pushed live via `session.queue_recalculated` — a client only sees the corrected value on its next
fetch. Closing this gap (teaching `tickPreStartDelays()` to broadcast both events, mirroring
`tickInProgressOverruns()`) is tracked as a follow-up, out of scope for the backend-derivation
change that introduced it. See `docs/LIVE_DELAY_SSE_BROADCASTING.md`'s own 2026-09-21 amendment.

Fired only when `delay_minutes` has genuinely stepped to a new five-minute multiple since the
last tick — never a repeat of an unchanged value, and never before the first full step (a
session five minutes old is not yet late; see §12.3a's own floor behaviour). Stops entirely once
the session is started: from that point the pre-start figure is frozen and this event will not
fire again for that session. The `started` transition (§7.2) does not itself carry the frozen
minutes — re-fetch the session (`STAFF_API_DOCS.md` §7.1, `delay_minutes`) if the exact frozen
value is needed at that moment.

---

## 8. How to Treat a Payload

Treat every event as a **hint to refresh**, not as the final word:

- It is safe to apply an event's fields directly to update the queue view optimistically (e.g.
  bump a row's displayed status or Expected Time immediately).
- On reconnect, or whenever in doubt, re-fetch the authoritative state via the existing REST
  endpoints (`GET /api/v1/staff/sessions/{sessionVisit}/visits`, `STAFF_API_DOCS.md` §7.3) —
  the stream gives no delivery guarantee (§13) and a missed event must never leave the queue
  view stale indefinitely.
- Never use an event to compute queue order, capacity, or Expected Time logic locally — only to
  decide *when* to re-render or re-fetch.

---

## 9. Connection Lifecycle

- **Heartbeat.** The server sends a comment line (`: hb`) roughly every 15 seconds to keep the
  connection alive through intermediate proxies. This carries no data and can be ignored by
  application code — it exists purely so the transport layer doesn't time the connection out.
- **Max stream lifetime.** The server closes the stream after roughly 120 seconds regardless of
  activity. This is expected, not an error — reconnect per below.
- **Reconnect strategy.** Whenever the stream closes for any reason (the max-lifetime cutoff, a
  heartbeat timeout, or a network drop), mint a fresh ticket (§5.1) and reopen the stream
  (§5.2). A ticket from a previous connection cannot be reused (§4).

---

## 10. Client Notes — Flutter

The Flutter staff app has no built-in `EventSource`. Use a streaming HTTP client (e.g. the
`http` package's streamed `Request`/`StreamedResponse`, or an SSE-capable package) against
`GET /api/v1/staff/events?ticket=...`, parsing `text/event-stream` frames manually or via the
chosen package. Follow the same ticket-mint-then-connect flow as every other client (§4) —
there is no alternate, header-based auth path for this endpoint.

On stream close, re-mint a ticket and reconnect (§9) — Dart's HTTP clients do not auto-reconnect
the way browser `EventSource` does, so this must be handled explicitly in application code.

## 11. Client Notes — Blade / plain JS

Native `EventSource` works directly:

```js
const res = await fetch('/api/v1/staff/events/ticket', {
  method: 'POST',
  headers: { Authorization: `Bearer ${accessToken}` },
});
const { data } = await res.json();
const stream = new EventSource(`/api/v1/staff/events?ticket=${data.ticket}`);
stream.onmessage = (e) => handleEvent(JSON.parse(e.data));
```

`EventSource` auto-reconnects on its own when the underlying connection drops, but it will
retry the **same URL**, and a used or expired ticket will always be rejected (§5.2) — so
`onerror` must re-mint a ticket and open a **new** `EventSource` instance rather than relying on
the browser's built-in retry.

---

## 12. Error Cases and Handling

| Case | Symptom | Client action |
|---|---|---|
| Access token missing/expired at ticket-mint | `401 UNAUTHENTICATED` from §5.1 | Standard token refresh flow (`STAFF_API_DOCS.md` §3), then retry the ticket mint |
| Ticket missing, unknown, expired, or already used | `401 INVALID_TICKET` from §5.2 | Mint a new ticket and retry — never retry with the same ticket |
| Heartbeat timeout / max-lifetime close / network drop | Stream simply ends | Mint a new ticket and reconnect (§9) — this is routine, not a failure to surface to the user |
| Any missed event | No direct signal | Re-fetch authoritative state via REST on reconnect and periodically while connected (§8) |

---

## 13. Non-Goals

- **No delivery guarantee.** Events are at-most-once and there is no replay or backfill of
  missed events — always be prepared to reconcile via REST.
- **No presence, typing, or read-receipt features.**
- **No mobile push notifications.** This stream only delivers while the app has an open
  connection in the foreground; background/offline delivery (APNs/FCM) is a separate,
  unimplemented feature.

---

## 14. Change Log

| Version | Date | Change |
|---|---|---|
| **v3** | **2026-09-20** | **New periodic trigger source, and a new event.** §2 now documents that a database commit is not the only thing that can fire an event: a per-minute scheduled sweep (`sessions:broadcast-live-delay-ticks`) recomputes two values that are derived on read and never written while they accrue — the pre-start delay (§12.3a) and the cascading model's live in-progress-overrun term — and dispatches an event whenever one has changed since the last sweep. The in-progress-overrun case reuses the existing `session.queue_recalculated` (§7.3) verbatim — same derivation, same payload shape, indistinguishable from a mutation-triggered occurrence. The pre-start case gets a **new event, `session.delay_ticked`** (§7.4), staff-only like `session.lifecycle_changed`, because no existing event's payload shape fits a session-level minutes figure with no per-visit change to report. Fired only on an actual five-minute step change, and stops once the session starts. No existing endpoint, field, or connection behaviour changed. |
| v2 draft | 2026-09-09 | **`postponed` added to `visit.changed`.** Postponement is now contracted in `STAFF_API_DOCS.md` §7.7, so the "No postponement events yet" non-goal is removed. A postponement emits one `postponed` event per affected appointment plus a single `session.queue_recalculated` for the patients who were not postponed but whose `expected_time` shifted behind them. A different-day postponement cancels the source and creates a new appointment, so it surfaces as `postponed` on the source and `booked` in the target session's stream rather than as one appointment changing session. No other event, field, or connection behaviour changed. |
| v1 draft | 2026-08-26 | Initial contract: ticket-based authentication, `visit.changed`, `session.lifecycle_changed`, and `session.queue_recalculated` events, clinic-scoped channel, connection lifecycle, and client notes for Flutter and Blade/JS. |

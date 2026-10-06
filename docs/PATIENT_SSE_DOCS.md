# MedLink — Patient Real-Time Updates (SSE) Documentation

**Status:** Draft contract for review · **Version:** v1 · **Audience:** Flutter mobile developers and Blade/JS web developers

---

## 1. Purpose and Scope

This document is the complete contract for **patient-facing** real-time updates delivered over
Server-Sent Events (SSE). It covers how a patient's own client learns — without polling — that
one of their own appointments changed: a status transition, a cancellation, or an Expected Time
recalculation caused by something else happening in the session (another patient finishing,
being delayed, or the session starting).

This is a companion to [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md), not a replacement for
it. Every field an SSE event carries also exists on that document's REST endpoints, and REST
remains the only source of truth — see §8.

Clinic-staff real-time updates are documented separately in
[`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md).

> **SSE is a notification channel, not a data channel.** A client must never treat an event
> payload as more authoritative than the REST response it mirrors, and must never derive
> booking, queue, or Expected Time logic from it — the server remains the sole authority
> (`PATIENT_API_DOCS.md` §1).

### Related documents

| Document | Covers |
|---|---|
| [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) | Patient REST API contract — the source of truth this stream only notifies about |
| [`STAFF_SSE_DOCS.md`](./STAFF_SSE_DOCS.md) | Clinic staff real-time updates |
| [`ARCHITECTURE.md`](./ARCHITECTURE.md) | System architecture |

---

## 2. Architecture Summary

Domain Services (booking creation, appointment status changes, session lifecycle actions)
dispatch a Laravel event after their database transaction commits. A listener publishes that
event to Redis. A dedicated SSE controller subscribes to the Redis channel scoped to the
authenticated patient and streams matching events to the open connection as they arrive.

**A database commit is not the only trigger.** *(Added 2026-09-20.)* Two Expected-Time
derivations are, by design, computed on read and never written while they accrue — the
pre-start delay and the cascading model's live in-progress-overrun term. Neither causes a
commit, so a scheduled per-minute sweep (`sessions:broadcast-live-delay-ticks`) recomputes
them and dispatches the same events below whenever a patient's own `expected_time` actually
moved as a result — see §7.2. It reuses the identical derivation and event shape; a client
needs no new parsing logic to receive it.

There is no Laravel Echo, no WebSocket, and no Pusher/Reverb involved — the stream is plain
`text/event-stream` over HTTP, authenticated with a short-lived ticket (§4) rather than a
broadcast channel handshake, because browser `EventSource` cannot send an `Authorization`
header.

---

## 3. Base URL

Base path for everything in this document: **`/api/v1/patient`**. All responses other than the
event stream itself use the standard envelope defined in `PATIENT_API_DOCS.md` §4.

---

## 4. Authentication Model

The patient's normal Sanctum access token (`Authorization: Bearer ...`) cannot be attached to
an `EventSource` connection — browsers give that API no way to set custom headers, and a
long-lived token must never be placed in a URL or query string where it can end up in logs,
browser history, or a proxy's access log.

Instead, the client exchanges its existing, already-authenticated session for a **single-use,
short-lived ticket**, and opens the stream with that ticket in the query string instead of the
real token:

1. Client calls `POST /api/v1/patient/events/ticket` with its normal `Authorization: Bearer`
   header (§5.1).
2. Server mints an opaque, random ticket bound to that patient, valid for **60 seconds**, and
   returns it.
3. Client immediately opens `GET /api/v1/patient/events?ticket=...` (§5.2).
4. The server validates the ticket, **consumes it (deletes it on first use)**, and only then
   begins streaming. A ticket can open exactly one connection — a second attempt with the same
   ticket is rejected, even within the 60-second window.
5. When the stream later closes (§9) and the client needs to reconnect, it must mint a **new**
   ticket — a ticket is never reusable across reconnects.

---

## 5. Endpoints

### 5.1 Mint a stream ticket

`POST /api/v1/patient/events/ticket`

Requires `Authorization: Bearer <patient access token>`, same as any other patient endpoint.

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
| 401 | `UNAUTHENTICATED` | Missing, expired, invalid, or revoked access token — same handling as every other patient endpoint (`PATIENT_API_DOCS.md` §5) |

### 5.2 Open the event stream

`GET /api/v1/patient/events?ticket={ticket}`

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

A patient's stream delivers events for **that patient's own appointments only**. It is scoped
server-side to the authenticated patient at ticket-mint time — there is no parameter to widen
or change the scope, and events for any other patient, or for clinic-wide session/queue
activity, are never sent on this channel (see `STAFF_SSE_DOCS.md` for the clinic-wide view).

---

## 7. Events

Every event is delivered as a standard SSE `data:` line containing one JSON object. The `event`
field inside that JSON identifies the event type (in addition to, or instead of, an SSE
`event:` line, depending on implementation — treat the JSON `event` field as authoritative).

### 7.1 `visit.changed`

Fired when one of the patient's own appointments is booked, has a status transition, or is
cancelled — by the patient themselves or by clinic staff.

```json
{
  "event": "visit.changed",
  "change_type": "status_changed",
  "visit_id": 4821,
  "clinic_id": 12,
  "patient_id": 901,
  "session_id": 355,
  "status": "late",
  "queue_number": 14,
  "expected_time": "2026-08-26T10:35:00+03:00",
  "actor": { "type": "staff", "id": 7 },
  "occurred_at": "2026-08-26T10:12:41+03:00"
}
```

| Field | Notes |
|---|---|
| `change_type` | `booked`, `status_changed`, `cancelled`, or `postponed` |
| `status` | Uses the **same patient-facing status set as `PATIENT_API_DOCS.md` §7.5/§9** — the internal `deferred` status is always shown as `late`, exactly as on the REST contract. Never `deferred`. |
| `queue_number` | May be absent/`null`, in **three different situations — decide from `status`, never from the `null` alone:** (1) *not yet assigned* — the unnumbered-staff-insertion case of the REST contract (`PATIENT_API_DOCS.md` §7.5), which only ever concerns a waiting appointment (`booked` / `late`); (2) a `cancelled` event, because a vacated appointment gives its number back to the place (Spec v8); (3) *(Spec v11, 2026-10-05)* a `status_changed` to `in_progress` for an appointment **examined out of turn**, which gave up its place and number by going in ahead of others — here `null` is **not** "not yet assigned" (see below) |
| `expected_time` | Same derivation as the REST contract; only ever moves later, never earlier. `null` when nothing is expected of the appointment: it is `cancelled` or finished, or *(Spec v11)* it is `in_progress` after being examined out of turn |
| `actor` | Who made the change — `patient` (the patient's own action) or `staff` |

**`postponed`** means the clinic moved this appointment later (`STAFF_API_DOCS.md` §7.7). It always
arrives as a pair: `postponed` for the appointment being replaced, then `booked` for the new one — which
carries a **new** `queue_number` and a later `expected_time`, whether the move is to a later hour the same
day or to another day. Show the new appointment; the postponed one is finished.
**A patient never postpones**; their own action remains cancellation.

**Examined out of turn — `status_changed` to `in_progress` with a `null` number and a `null`
time.** *(New in Spec v11, 2026-10-05.)* When clinic staff take a waiting appointment into
the room ahead of others who are still waiting, that appointment's event reads:

```json
{
  "event": "visit.changed",
  "change_type": "status_changed",
  "visit_id": 4821,
  "clinic_id": 12,
  "patient_id": 901,
  "session_id": 355,
  "status": "in_progress",
  "queue_number": null,
  "expected_time": null,
  "actor": { "type": "staff", "id": 7 },
  "occurred_at": "2026-08-26T09:20:03+03:00"
}
```

- **`null` here is not "not yet assigned".** The patient gave up their place and number by
  going in ahead of the others. Do **not** show *"Queue number will be assigned when you are
  called."* — the patient is with the doctor. Show the existing `in_progress` copy (*"you
  are now with the doctor"*), no number, and "—" for the time. The rule is by status:
  `queue_number: null` on a waiting appointment (`booked` / `late`) means "assigned when
  called"; on `in_progress` it means the patient is in the room; on `completed`, `cancelled`
  and `no_show` there is no waiting copy at all.
- **Same appointment.** `visit_id` is unchanged, and there is **no** replacement appointment
  and no `booked` event for it — unlike a postponement (`postponed`, then `booked` with a
  new `visit_id`, above). Keep tracking the same `visit_id`. Its later `completed` event
  also carries `queue_number: null` and `expected_time: null`.
- **The number can reappear on someone else.** The place the patient left can be taken by
  the clinic's next booking, and that new appointment (a different `visit_id`) receives the
  place's number. Match events by `visit_id`, never by number.
- A patient who is simply next — nobody waiting sits ahead of them — keeps their number and
  place, so their `in_progress` event carries them as usual. An unnumbered staff insertion
  that reaches the room in its turn also reads `in_progress` with `queue_number: null`;
  render it the same way.

### 7.2 `session.queue_recalculated`

Fired when something elsewhere in the session (another patient's status change, the session
starting, etc.) causes **this patient's own** Expected Time to be recalculated. Only sent when
this patient's own Expected Time actually changed — not on every session event.

**Also fired by the periodic live-delay tick, not only by a mutation.** *(Added 2026-09-20,
§2.)* When the currently-in-progress patient ahead in the queue keeps a consultation running
past its assumed end, every later patient's `expected_time` keeps moving purely with the
passage of time — nobody books, cancels, or changes status to cause it. A per-minute sweep
recomputes it and fires this same event when it does. The payload is identical either way; a
client cannot tell, and does not need to, which trigger caused it.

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

On the patient channel, `changes` contains exactly one entry — this patient's own line. The
array shape is kept identical to the clinic-wide staff version (`STAFF_SSE_DOCS.md` §7.3) so
client code can share a parser.

**Patients behind an out-of-turn consultation.** *(New in Spec v11, 2026-10-05.)* When
clinic staff take a patient into the room ahead of others who are still waiting (§7.1), that
consultation occupies the doctor for its full duration, so every appointment whose slot
overlaps it is moved **later** — never earlier. Each such patient receives this event with
an entry for **their own** visit carrying the later `expected_time`; a patient the push does
not reach (an unclaimed position in the queue absorbs it) receives nothing. The patient
examined out of turn is **not** in `changes` — their own change arrives as the
`visit.changed` event of §7.1. Nothing else is sent for the later time: no new event type
and no push notification. Example (15-minute consultations, clock 09:20): the patient shown
09:30 receives `09:35`, the patient shown 09:45 receives `09:50`, and the patient shown
10:30 behind an empty position receives nothing. While the out-of-turn consultation outlasts
its assumed duration, the times behind it keep moving with the clock, and the periodic sweep
of §2 delivers those as the same event.

There is no `session.lifecycle_changed` event on the patient channel. Session lifecycle actions
(start, pause, resume, completion, day cancellation) are staff-only events — see
`STAFF_SSE_DOCS.md` §7.2. When a lifecycle action affects this patient's Expected Time, that
arrives as `session.queue_recalculated`.

---

## 8. How to Treat a Payload

Treat every event as a **hint to refresh**, not as the final word:

- It is safe to apply an event's fields directly to update the UI optimistically (e.g. bump the
  displayed status or Expected Time immediately).
- On reconnect, or whenever in doubt, re-fetch the authoritative state via the existing REST
  endpoints (`GET /api/v1/patient/visits/{visit}`, `PATIENT_API_DOCS.md` §7.6) — the stream
  gives no delivery guarantee (§13) and a missed event must never leave the UI stale
  indefinitely.
- Never use an event to compute booking, queue, or Expected Time logic locally — only to decide
  *when* to re-render or re-fetch.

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

The Flutter app has no built-in `EventSource`. Use a streaming HTTP client (e.g. the `http`
package's streamed `Request`/`StreamedResponse`, or an SSE-capable package) against
`GET /api/v1/patient/events?ticket=...`, parsing `text/event-stream` frames manually or via the
chosen package. Follow the same ticket-mint-then-connect flow as every other client (§4) —
there is no alternate, header-based auth path for this endpoint.

On stream close, re-mint a ticket and reconnect (§9) — Dart's HTTP clients do not auto-reconnect
the way browser `EventSource` does, so this must be handled explicitly in application code.

## 11. Client Notes — Blade / plain JS

Native `EventSource` works directly:

```js
const res = await fetch('/api/v1/patient/events/ticket', {
  method: 'POST',
  headers: { Authorization: `Bearer ${accessToken}` },
});
const { data } = await res.json();
const stream = new EventSource(`/api/v1/patient/events?ticket=${data.ticket}`);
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
| Access token missing/expired at ticket-mint | `401 UNAUTHENTICATED` from §5.1 | Standard token refresh flow (`PATIENT_API_DOCS.md` §5), then retry the ticket mint |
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
| **v4 (Spec v11)** | **2026-10-05** | **An appointment examined out of turn.** `visit.changed` for a `status_changed` to `in_progress` may carry `queue_number: null` **and** `expected_time: null` — the patient gave up their place and number by going in ahead of others who were still waiting. `null` there is not "not yet assigned": decide from `status` (§7.1). It is the same `visit_id` — there is no replacement appointment, unlike `postponed` followed by `booked`. `session.queue_recalculated` now also reaches the patients pushed later by such a consultation (an entry for their own visit with a later `expected_time`; §7.2). **No new event type, no new field, no push notification.** The §7.1 field table is updated to match. **Corrections in the same pass:** the v2 entry's account of postponement was stale and is annotated in place — a postponed patient always receives a new `queue_number`, and both same-day and different-day moves arrive as `postponed` then `booked`, never `cancelled`. |
| **v3** | **2026-09-20** | **`session.queue_recalculated` may now be triggered by a periodic sweep, not only by a database commit.** §2 and §7.2 both note the new trigger: `sessions:broadcast-live-delay-ticks` recomputes Expected Time every minute for a session with a currently-overrunning in-progress consultation (the only case where a patient's own `expected_time` can move with no mutation to hang an event off), and fires this identical event, with the identical payload shape, when it does. No new event type, no new field, no client-visible difference from a mutation-triggered occurrence. |
| v2 draft | 2026-09-09 | **`postponed` added to `visit.changed`.** Postponement is now contracted in `STAFF_API_DOCS.md` §7.7, so the "No postponement events yet" non-goal is removed. A `postponed` event means the clinic moved the appointment later; `queue_number` is unchanged for a same-day move, while a move to another day arrives as `cancelled` for the old appointment and `booked` for the new one. *(Corrected 2026-10-05: both halves of that sentence are stale. Since Scheduling Spec v6.2 (2026-09-12) a postponed patient **always** receives a new `queue_number`, same day or another day, and the implementation always publishes `postponed` for the old appointment followed by `booked` for the new one — for a move to another day as well — and never `cancelled`. See §7.1.)* Patients still cannot postpone — their own action remains cancellation. No other event, field, or connection behaviour changed. |
| v1 draft | 2026-08-26 | Initial contract: ticket-based authentication, `visit.changed` and `session.queue_recalculated` events, connection lifecycle, and client notes for Flutter and Blade/JS. |

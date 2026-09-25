# MedLink Notification System — Implementation Plan

**Status:** Implemented (Phases 1–4 of §4 are in code; see the notification-system audit for the file-by-file evidence). This document remains the catalogue and design record — read it for *why* each type and rule exists, not as a "not built yet" notice.
**Scope:** Patient- and staff-facing notifications, delivered via Firebase Cloud Messaging (FCM) today, with SMS designed-in as a future channel.
**Relationship to other docs:** Complements `ARCHITECTURE.md` §"Notifications" (previously marked TBD — this document resolves that TBD), `docs/PATIENT_SSE_DOCS.md` / `docs/STAFF_SSE_DOCS.md` (in-app real-time delivery), and `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` (source of the capacity/session-state facts some notifications read from).

---

## 1. Design principles

1. **Firebase only, today.** Every notification type resolves to the `fcm` channel right now. Nothing in this plan hardcodes that assumption into business logic — channel selection is a config-driven mapping, never an `if/else` scattered across services.
2. **Business logic stays in Services; notification dispatch is a side effect of domain events**, not a new source of business rules. No notification-triggering code decides booking, capacity, session, or queue outcomes — it only reacts to outcomes already committed by `BookingService`, `SessionLifecycleService`, and `VisitStatusService`.
3. **Reuse existing conventions** — the SSE system's `Event → Listener → dedicated delivery service` shape, the `DB::afterCommit()` discipline, the `ApiErrorCode` / `DomainRuleException` pattern, and the existing route/middleware conventions in `patient.php` / `staff.php`.
4. **No invented domain rules.** This plan does not design any endpoint's own logic, authorization, or request shape — including session open/close, cancellation, and postponement. It reacts to their committed outcomes only.
5. **OTP is out of scope.** OTP delivery is a pre-existing, working flow and is explicitly **not** touched, remodeled, or routed through the new notification system (see §6).

---

## 2. Notification catalogue

Legend — **Channel today:** always `fcm` per current product direction. **SMS-suitable later:** informational note on whether the type is a good candidate for SMS once that channel exists; no SMS work happens now (§7.2).

### 2.1 Patient-facing

| # | Type | Trigger (committed domain outcome) | Recipient | Payload | Timing | Channel today / SMS note | Idempotency |
|---|---|---|---|---|---|---|---|
| P1 | OTP send / resend | Existing OTP flow | Patient | — | Real-time | **Out of scope** — untouched (§6) | Existing flow's own |
| P2 | Booking confirmation | `BookingService::create()` succeeds (`VisitChanged`, `changeType='booked'`) | Patient | visit id, clinic/doctor name, appointment date, queue number (or the "assigned when called" message if unassigned per Booking Policy), booking channel | Queued | `fcm`; SMS good future fit (high-value, low-frequency) | One notification per visit creation; dedupe key `(visit_id, purpose='confirmation')` |
| P3 | Appointment reminder — 2 hours before | Scheduled job: `now()` is 2 hours before the visit's current Expected Time, for any active (not cancelled/completed) visit | Patient | visit id, doctor name, expected time | Queued (scheduled) | `fcm`; SMS good future fit | One send per visit per reminder window; dedupe via a `notifications` row `(visit_id, purpose='reminder')` |
| P4 | Appointment reminder — 1 day before (Advance bookings only) | Scheduled job: 24 hours before the session date, **only** for visits whose `booking_channel = advance`. Daily bookings never receive this reminder, since a Daily booking is created inside the same-day window and has no meaningful 24-hour-prior point. | Patient | visit id, doctor name, appointment date | Queued (scheduled) | `fcm`; SMS good future fit; maps to the existing `confirmation_24h` purpose value | One send per visit; dedupe on `(visit_id, purpose='confirmation_24h')` |
| P5 | Delay / late-session notice — every additional 30 minutes of accumulated delay | Fires each time the session's derived accumulated delay crosses another full 30-minute increment (observed on `SessionLifecycleChanged` / `SessionQueueRecalculated`), for every patient with an active, not-yet-called visit in that session | Patient | visit id, session id, new accumulated delay (minutes), updated Expected Time | Real-time (queued dispatch, time-sensitive) | `fcm` (must arrive promptly; SMS a weaker future fit given frequency/cost) | Dedupe by `(session_id, patient_id, delay_bucket)` where `delay_bucket = floor(accumulated_delay_minutes / 30)` — a patient is never notified twice for the same 30-minute step |
| P6 | Emergency / urgent notice | A staff-performed **session close** or **cancellation** that requires an urgent patient notice, observed as a committed `SessionLifecycleChanged` transition (`completed` / `cancelled`). Postponement is contracted (`STAFF_API_DOCS.md` §7.7) but not yet implemented, and when it lands it will **not** arrive on this event — see §2.3. Postponement notifications remain P9, deferred (§7.1). See §2.3. | Every patient with an active, not-yet-called visit in the affected session | session id, transition that caused it, reason (staff-entered, where the originating action supplies one), next-step instruction | Real-time | `fcm`; SMS strongly suited later (must reach the patient even when the app is closed) | One notification per `(session_id, transition instance)` per patient |
| P7 | Cancellation — patient-initiated (confirmation to self) | `VisitStatusService::cancelByPatient()` | Patient (confirmation of their own action) | visit id, cancelled appointment time | Queued | `fcm` | Dedupe on `(visit_id, purpose='cancellation', actor=patient)` |
| P8 | Cancellation — staff-initiated (patient must be informed) | `VisitStatusService::cancelByStaff()` | Patient | visit id, cancelled appointment time, reason (if staff supplied one) | Real-time (patient needs to know promptly, especially same-day) | `fcm`; SMS good future fit | Dedupe on `(visit_id, purpose='cancellation', actor=staff)` |
| P9 | Postponement notice | `VisitPostponed`, dispatched once per affected appointment from `PostponementService::publish()` (§7.1 deferral lifted by product decision) | Patient whose appointment moved | new visit id, previous (source) visit id, session id, clinic id, new expected time, queue number (if assigned), `is_different_day` flag, doctor's name (public clinic-directory information, not PHI — deliberately included; the patient's own name is not) | Real-time | `fcm` | Dedupe on `(previous_visit_id, purpose='postponement')` — one notice per moved appointment, keyed on the source appointment it kept its identity from (§11a) |
| P10 | Clinic-initiated schedule-template change | A committed weekly-template edit cascade changes an existing future appointment's Expected Time without postponing it | Patient whose appointment time changed | visit id, session id, clinic id, new expected time | Real-time | `fcm` | Dedupe on `(visit_id, new_expected_time, purpose='schedule_template_change')` |

### 2.2 Staff-facing

| # | Type | Trigger | Recipient | Payload | Timing | Channel today | Idempotency |
|---|---|---|---|---|---|---|---|
| S1 | Consultation still open reminder — repeating every 7 minutes | The planned consultation duration for an in-progress visit has elapsed (`visit.started_at + consultation_duration < now()`) and status is still `in_progress` (i.e. "Finish Examination" not pressed). Repeats every 7 minutes until the status changes. | Clinic staff with the **`secretary`** role in that clinic. If the clinic has no active `secretary`, fall back to the clinic's **`doctor`** staff member. Both are `clinic_staff` rows (`role` enum is `['doctor','secretary']`), so both are ordinary notifiable recipients holding device tokens — no extra modelling needed. | visit id, patient info already visible to that staff member, minutes overdue | Real-time (queued scheduled check) | `fcm` | Dedupe by `(visit_id, purpose, elapsed_bucket)` where `elapsed_bucket = floor(overdue_minutes / 7)` |
| S2 | Session not started at planned time — repeating every 15 minutes | Scheduled job: planned start has passed and `actual_started_at IS NULL` for the `SessionVisit`. Repeats every 15 minutes until the session is actually started or otherwise resolved (cancelled/closed). **Notification-only** — this job never calls `SessionLifecycleService::start()` and never mutates session state, consistent with "session start is an explicit staff action, never a clock event." | Clinic staff with the **`secretary`** role in that clinic; fall back to the clinic's **`doctor`** staff member if no secretary exists (same rule as S1, applied for consistency) | session id, planned start time, minutes overdue | Real-time | `fcm` | Dedupe by `(session_id, purpose, overdue_bucket)` where `overdue_bucket = floor(overdue_minutes / 15)` |
| S3 | Patient cancelled their appointment | `VisitStatusService::cancelByPatient()` | Clinic staff with the `secretary` role; fall back to the clinic's `doctor` staff member | visit id, patient/queue info, cancelled time | Queued | `fcm` | Dedupe on `(visit_id, purpose='cancellation', actor=patient)` |
| S4 | Capacity reached / about to be reached | `BookingService::assertCapacityPermits()` / `CapacityAssessment` — fired when a booking causes the existing live-derived `over_capacity_count` to become `> 0`, or when active booked visits reach `max_patients` exactly | Clinic staff with the `secretary` role; fall back to the clinic's `doctor` staff member | session id, current booked count, `max_patients`, resulting `over_capacity_count` | Queued (informational heads-up — patient bookings over capacity are already hard-refused by the Booking Policy; this does not gate anything) | `fcm` | One notification per session per capacity-threshold crossing (exactly-at-capacity, then each subsequent over-capacity booking), not per request |
| S5 | Postponement notice — clinic's copy | Same `VisitPostponed` event as P9 | Clinic staff with the `secretary` role; fall back to the clinic's `doctor` staff member | Same payload shape as P9 | Real-time | `fcm` | Dedupe on `(previous_visit_id, purpose='staff_postponement', staff_id)` |

### 2.3 P6 trigger boundary

P6 fires on a committed session **close** or **cancellation** performed by staff. **It does not fire on postponement.**

*(Corrected 2026-09-09.)* Earlier revisions of this plan assumed postponement would arrive as "an additional `SessionLifecycleChanged`-style trigger". Now that postponement is contracted (`STAFF_API_DOCS.md` §7.7), that assumption is known to be wrong: a postponement emits `visit.changed` with `change_type: "postponed"` per affected appointment plus one `session.queue_recalculated`, and changes no session status at all. It is an appointment-level event, not a session-lifecycle one. Notifying on it is therefore genuinely P9's problem and is **not** absorbed by P6 (§7.1). The notification system's responsibility stops at reacting to the committed outcome: it does **not** design, own, or alter the session open/close, cancellation, or postponement endpoints, their authorization, or their request shapes.

Both triggers are already carried by the existing `SessionLifecycleChanged` event (transitions `completed` and `cancelled`), so **no new domain event is introduced for P6**. One factual note for implementers, not a rule change: today the `cancelled` transition comes from the staff-performed `cancelDay()` action, whereas `completed` is derived from visit state by `completeIfFinished()` rather than from a distinct staff button. The listener therefore reacts to whichever of these transitions actually occurs, without asserting a staff actor that the event does not carry. The same event also carries `started`, available if an urgent-notice-on-open case is ever wanted — no such case is in scope now.

---

## 3. Channel abstraction and delivery architecture

### 3.1 Channel selection

A config file, `config/notifications.php`, maps each notification type to an ordered list of channels:

```
'channels' => [
    'booking_confirmation'      => ['fcm'],
    'appointment_reminder'      => ['fcm'],
    'appointment_reminder_24h'  => ['fcm'],
    'delay_notice'              => ['fcm'],
    'emergency_notice'          => ['fcm'],
    'cancellation'              => ['fcm'],
    'staff_consultation_open'   => ['fcm'],
    'staff_session_not_started' => ['fcm'],
    'staff_patient_cancelled'   => ['fcm'],
    'staff_capacity_reached'    => ['fcm'],
],
```

Every entry is `['fcm']` today. Moving a type to SMS, or to both, is a one-line config change — no business logic, event, or listener changes. This satisfies the "trivial to move channel later" requirement. The array is deliberately shaped to accept `'sms'` as a value, but no SMS channel class ships and no provider is selected (§7.2).

### 3.2 Notification classes and channels

- One `Illuminate\Notifications\Notification` subclass per catalogue entry (e.g. `App\Notifications\BookingConfirmed`, `App\Notifications\DelayNotice`). Each implements `via($notifiable)` by reading `config('notifications.channels.<key>')` rather than hardcoding `['fcm']` — this is the single seam that keeps "which channel(s)" a configuration decision.
- A thin `App\Notifications\Channels\FcmChannel` is the only class that talks to the FCM HTTP API: it resolves the notifiable's active device tokens (§3.5), builds the payload, and sends.
- `$notifiable` is the `Patient` or `ClinicStaff` model; both gain `routeNotificationForFcm()` returning their active tokens, following Laravel's standard `routeNotificationFor{Channel}` convention.
- Staff recipient resolution (secretary, falling back to doctor — S1–S4) lives in **one** place, a small `NotificationRecipientResolver` service, so the rule is stated once rather than repeated in four listeners.

### 3.3 Trigger layer — reusing existing domain events

| Catalogue entry | Event | Listener |
|---|---|---|
| P2 Booking confirmation | `VisitChanged` (`changeType='booked'`) — existing | `SendBookingConfirmation` |
| P7 / P8 / S3 Cancellation | `VisitChanged` (`changeType='cancelled'`) — existing | `SendCancellationNotice` (branches on `$event->actor['type']` for patient-confirmation vs staff-notified-patient vs staff-notified-of-patient-cancel) |
| P5 Delay notice | `SessionQueueRecalculated` / `SessionLifecycleChanged` — existing | `SendDelayNotice` (computes the 30-minute bucket, dedupes) |
| P10 Schedule-template change | `ScheduleTemplateCascadeService` after commit — existing cascade outcome, no new domain event | Direct dispatch of `NotificationType::ScheduleTemplateChange` |
| P6 Emergency notice | `SessionLifecycleChanged` (`completed` / `cancelled`) — existing, **no new event** (§2.3) | `SendEmergencyNotice` |
| S4 Capacity reached | New event `CapacityThresholdReached`, dispatched from `BookingService` inside the existing `DB::afterCommit()` pattern — no existing event carries capacity figures | `SendCapacityAlert` |
| P9 / S5 Postponement notice | New event `VisitPostponed`, dispatched from `PostponementService::publish()` (itself running after the owning transaction has committed — see that method's own docblock) — no existing event names both the source and the replacement appointment together (§7.1) | `SendPostponementNotice` (dispatches P9 to the patient and S5 to the clinic from the same event) |

Listeners live under `App\Listeners\Notifications\` and are registered explicitly in `AppServiceProvider` following the existing `configureRealtimeListeners()` pattern (e.g. a new `configureNotificationListeners()`). Multiple listeners may subscribe to the same event; the existing SSE `Publish*` listeners are untouched.

### 3.4 Scheduled jobs (time-based reminders — no domain event to hook)

Three Scheduler entries, each a thin command that reads state and dispatches notifications, never mutating domain state:

| Job | Cadence | Query |
|---|---|---|
| `SendAppointmentReminders` | Every 5 minutes | Active visits whose Expected Time falls in the next 2-hour reminder window (P3); active `advance`-channel visits whose session date falls in the next 24-hour reminder window (P4) |
| `CheckSessionsNotStarted` | **Every 15 minutes**, matching S2's repeat cadence so each tick either finds a newly-overdue session or re-notifies one still unstarted | `SessionVisit` rows where planned start has passed and `actual_started_at IS NULL`, excluding sessions already cancelled or closed |
| `CheckOpenConsultations` | Every 7 minutes, matching S1's repeat cadence | `Visit` rows with `status='in_progress'` where `started_at + consultation_duration < now()` |

Each job checks/writes a `notifications` row before dispatching, enforcing the bucket-based dedupe rules in the catalogue (30-minute, 15-minute, 7-minute buckets) so a late or overlapping scheduler tick cannot double-send.

### 3.5 Device tokens

New table `device_tokens`, polymorphic owner:

```
device_tokens
  id
  owner_type      -- morph: Patient | ClinicStaff
  owner_id
  token           -- unique
  platform        -- 'android' | 'ios' | 'web' (allowlisted)
  last_seen_at
  created_at, updated_at
```

- `POST /patient/device-tokens` and `POST /staff/device-tokens` — same prefix/middleware conventions as existing routes (`auth:patient` / `auth:staff`, `throttle:api-write`); thin controller → `DeviceTokenService::register($owner, $token, $platform)`, upserting on `token` so re-registration after reinstall or token rotation just updates owner and `last_seen_at`.
- Registration is idempotent by virtue of the upsert-on-token; no idempotency key is needed for this endpoint.
- Tokens are scoped to the authenticated owner only — a caller can never register a token against another patient, staff member, or clinic.
- FCM `UNREGISTERED` / `INVALID_ARGUMENT` responses mark the token for removal (§3.7).

### 3.6 Schema: extending the existing `notifications` table

Additive migration on the existing table (no parallel delivery table):

```
channel               -- 'fcm' | 'sms' (allowlisted)
status                -- 'pending' | 'sent' | 'failed', default 'pending'
sent_at               -- nullable
provider_message_id   -- nullable (FCM message id, or a future SMS provider's id)
failure_reason        -- nullable, short non-PHI failure code (never a raw provider error dump)
```

`purpose` keeps its existing values (`reminder`, `confirmation_24h`, `queue_update`, `emergency_notice`, `cancellation`) and gains the staff-facing purposes required by §2.2 (`staff_consultation_open`, `staff_session_not_started`, `staff_capacity_reached`) — an additive enum change reviewed alongside the migration.

### 3.7 Retention and pruning policy

No retention rule previously existed in the project docs; these are the adopted defaults, adjustable later:

- **`notifications` rows** — retained **90 days**, then soft-deleted (the table already has `SoftDeletes`) by a daily `PruneOldNotifications` job. A longer-interval hard delete of soft-deleted rows can be added later if storage warrants; not built now.
- **`device_tokens`** — hard-deleted (an invalid token has no audit or medical value) in two cases: (a) immediately, when FCM reports the token unregistered/invalid on send; (b) when `last_seen_at` is older than **60 days**, via the same daily job, on the assumption the app was uninstalled or the device is stale.

---

## 4. Implementation steps / phased build-out

### Phase 1 — Foundations
1. `device_tokens` table (§3.5) and the two registration endpoints, with owner-scoped authorization.
2. Additive `notifications` table migration (§3.6).
3. `config/notifications.php` channel map (§3.1), every type `['fcm']`.
4. `FcmChannel` (§3.2) and `routeNotificationForFcm()` on `Patient` and `ClinicStaff`.
5. `NotificationRecipientResolver` — the single home for the secretary-then-doctor staff rule.
6. Queued dispatch job on the existing Redis queue connection, with Laravel's standard retry/backoff and non-PHI logging.

### Phase 2 — Event-driven notifications (existing events, no new machinery)
7. P2 booking confirmation — `VisitChanged` / `booked`.
8. P7, P8, S3 cancellations — `VisitChanged` / `cancelled`.
9. P5 delay notice — 30-minute bucket logic on the existing delay data.
10. P6 emergency notice — `SessionLifecycleChanged` (`completed` / `cancelled`), per §2.3.
11. S4 capacity alert — new `CapacityThresholdReached` event from `BookingService` (the one new event in this plan).

### Phase 3 — Scheduled jobs
12. `SendAppointmentReminders` — P3 (2 hours) and P4 (1 day, Advance only).
13. `CheckSessionsNotStarted` — S2, running and re-notifying **every 15 minutes**; notification-only, never starts a session.
14. `CheckOpenConsultations` — S1, running and re-notifying every 7 minutes.

### Phase 4 — Retention and pruning
15. `PruneOldNotifications` daily job — 90-day notification retention and 60-day stale-token pruning (§3.7).

### Phase 5 — P9 / S5 postponement notice (implemented 2026-09-22)
16. `App\Events\VisitPostponed` — the one new event this phase introduces, for the same reason `CapacityThresholdReached` was in Phase 2: no existing event named both the source and the replacement appointment together.
17. `App\Listeners\Notifications\SendPostponementNotice` — dispatches P9 to the patient and S5 to the clinic from the same event.

### Deferred — not scheduled
- **SMS channel implementation** — on hold; no provider selected (§7.2). The config map already accepts `'sms'`, so adding it later requires no change to any listener, event, or service.

Every phase carries: recipients resolved strictly from the domain event's own IDs (never client input), queued delivery so no HTTP request waits on FCM, and logs that record notification type and IDs but never patient name, phone, or medical detail.

---

## 5. Client reception guide

### 5.1 Flutter (Patient + Staff apps)

- Initialize the FCM SDK on app start and request notification permission (explicit prompt on iOS; runtime permission on Android 13+).
- On permission grant and on every `onTokenRefresh` callback, call `POST /patient/device-tokens` or `POST /staff/device-tokens` with the token and platform.
- **Foreground messages** must be rendered by the app itself (FCM does not reliably auto-display a system notification in the foreground) — e.g. an in-app banner.
- **Background / terminated messages** use FCM's system notification display; tapping deep-links via the payload's `type` plus the relevant id (e.g. `type=delay_notice, visit_id=123` → that visit's queue-tracking screen).
- Payload is a **data-only** message — an id/type reference, not message prose, so the app controls rendering and no PHI travels beyond what the client already holds for that visit:
  ```
  { "type": "delay_notice", "visit_id": "123", "session_id": "45", "delay_minutes": "30" }
  ```

### 5.2 Blade dashboards (Patient + Staff)

- Reuse the existing SSE infrastructure for in-tab delivery: notification events publish to the same per-patient / per-clinic-staff Redis channels (`RealtimeChannel::patient()` / `RealtimeChannel::staffClinic()`) already used for `VisitChanged` / `SessionLifecycleChanged`, via the existing ticket issuance and `SseStream`.
- This deliberately extends the SSE system's documented scope: its stated non-goal ("no mobile push notifications") still holds — this concerns the **browser tab only**. Reviewers should see that expansion called out rather than assumed.
- FCM remains authoritative for background, offline, and mobile delivery; SSE fires only while a tab is open. No separate polling endpoint is introduced.

### 5.3 Failure modes

| Condition | Behavior |
|---|---|
| Token invalid/expired (FCM `UNREGISTERED`) | `FcmChannel` catches it, deletes the `device_tokens` row immediately (§3.7); the `notifications` row is marked `status='failed'`, `failure_reason='token_invalid'` |
| Notifications disabled at OS level | Not detectable server-side; a known, unavoidable gap. The app should surface its own in-app banner — a client UX decision, outside this backend plan |
| User offline when sent | The queued job still runs; FCM queues the message per its own TTL. Laravel's retry policy covers transient send failures, not device offline state |
| No device token registered | Dispatch is a no-op for that notifiable; the `notifications` row is still written with `status='failed'`, `failure_reason='no_token'` for visibility. Not a system error — simply an unregistered device |

---

## 6. OTP — explicitly out of scope

OTP send/resend keeps using its existing, working delivery path (SMS). It is **not** migrated to the `config/notifications.php` channel abstraction, **not** given a `notifications` table row or purpose value, and **not** touched by any change in this plan. Unifying OTP under this system would be a separate, explicitly-scoped change.

---

## 7. Deferred items

One item remains deferred:

### 7.1 Postponement notifications (P9 / S5) — implemented

*(Updated 2026-09-22.)* The product decision this section was waiting on has been made: yes, both the postponed patient and the clinic receive a push, one type covering the same-day and different-day path alike (`is_different_day` on the payload is what distinguishes them), data-only per the existing convention — the client builds the Arabic body text itself, as for every other type. The doctor's name travels in the payload as public clinic-directory information; the patient's own name does not.

Per the correction below, `VisitChanged('postponed', ...)` alone doesn't carry enough — a postponement moves a patient from one appointment row to another, and no existing event named both. A dedicated event, `App\Events\VisitPostponed`, is dispatched once per affected appointment from `PostponementService::publish()`, carrying the source visit, the new visit, the `is_different_day` flag, and the already-computed new Expected Time. `App\Listeners\Notifications\SendPostponementNotice` reacts to it, dispatching `NotificationType::Postponement` to the patient and `NotificationType::StaffPostponement` to the clinic (via the same secretary-then-doctor `NotificationRecipientResolver` every other staff type uses).

One deliberate non-change: a same-day postponement's replacement appointment still fires the ordinary `VisitChanged('booked', ...)`, which still triggers the existing P2 booking-confirmation push exactly as it did before this feature. A postponed patient therefore receives both the confirmation and the postponement notice for the same move — decided explicitly rather than suppressed, so the confirmation-on-booked behavior stays uniform across every path that creates a visit.

The correction from the prior revision still holds as history: postponement is an appointment-level event (`visit.changed` with `change_type: "postponed"`), not a session-lifecycle transition, so it was never something P6's trigger set could absorb — P9 needed its own trigger, which is what `VisitPostponed` now is.

### 7.2 SMS channel — on hold, no provider selected

The SMS channel remains designed-in but unimplemented: the §3.1 config map accepts `'sms'` as a channel value, and `notifications.channel` accepts it as a column value, but no provider is chosen, named, or configured, and no SMS channel class ships. Adding SMS later is a config change plus one channel class — no changes to business logic, events, listeners, or notification definitions.

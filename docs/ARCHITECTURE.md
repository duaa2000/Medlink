# MedLink — Architecture

This document explains the high-level architecture of the MedLink system and the reasoning behind key technical decisions.

## User Types & Access Channels

MedLink has **three distinct user types**, each authenticated through its own Sanctum guard:

| User Type | Auth Table | Guard | Access Channel(s) |
|---|---|---|---|
| System Admin | `users` | `web` | **Filament admin panel only** (Livewire, session-based) |
| Clinic Staff (Doctor / Secretary) | `clinic_staff` | `clinic_staff` | Flutter app **or** web dashboard (Blade) |
| Patient | `patients` | `patient` | Flutter app **or** web dashboard (Blade) |

**Filament is used exclusively by the System Admin.** It is not the interface doctors or secretaries use — that was an earlier assumption that has since been corrected. Clinic staff and patients are each offered two equivalent ways to reach the system: the Flutter mobile app, or a browser-based dashboard built with Blade. Both channels talk to the same backend (Services/Models), so functionality is not duplicated — only the presentation layer differs per channel.

## System Overview

```
┌──────────────────┐   ┌───────────────────┐   ┌──────────────────┐   ┌───────────────────┐
│   Flutter App     │   │   Blade Web App    │   │   Flutter App      │   │  Filament Admin    │
│  (Clinic Staff)    │   │ (Clinic Staff)     │   │   (Patient)         │   │  (System Admin)    │
└─────────┬──────────┘   └─────────┬──────────┘   └─────────┬──────────┘   └─────────┬──────────┘
          │ REST API (JSON)         │ Session (Blade)         │ REST API (JSON)         │ Livewire (session)
          │ guard: clinic_staff     │ guard: clinic_staff     │ guard: patient          │ guard: web
          └────────────┬────────────┴────────────┬────────────┴────────────┬────────────┘
                        │                         │                         │
                        └─────────────────────────┼─────────────────────────┘
                                                    │
                                          ┌─────────▼─────────┐
                                          │    Laravel App     │
                                          │ (Services / Models) │
                                          └─────────┬─────────┘
                                                     │
                                ┌────────────────────┼────────────────────┐
                                │                                          │
                        ┌───────▼───────┐                        ┌────────▼────────┐
                        │     MySQL      │                        │      Redis       │
                        │    (data)      │                        │ (cache / queue)  │
                        └────────────────┘                        └──────────────────┘
```

The Blade web dashboard for clinic staff (doctor/secretary) is built, at `/staff/*`, alongside the patient one at `/patient/*`. Both follow the same shape and neither duplicates any business logic:

- The Blade page controller renders a shell, authorizes through the same Policies the API uses, and queries nothing.
- The browser fetches its data same-origin from `staff/api/*` (`routes/web/staff-api.php`) or `patient/api/*` (`routes/web/patient-api.php`).
- Those groups **re-mount the very same `Api\V1\*` controllers** under the session guards `staff_web` / `patient_web`, rather than reimplementing them. Every one of those controllers resolves its actor through `$request->user()`, so it behaves identically on either transport.

Live updates reach both dashboards over the existing SSE streams: the browser mints a single-use ticket on the session-authenticated route and spends it on the canonical `/api/v1/{staff,patient}/events`, which is the same stream the Flutter app consumes.

## Why a Monorepo?

Backend, and mobile app live in a single Git repository. At MVP stage, this keeps Docker configuration, documentation, and coordination in one place. Splitting into separate repositories can happen later if the team grows or release cycles diverge.

## Why Laravel + Filament for the System Admin?

The system admin's needs (managing doctors, clinics, specializations, governorates, and other reference/lookup data) are a classic CRUD-heavy admin interface. Filament provides ready-made tables, forms, and filters on top of Laravel, avoiding the need to hand-build these screens — saving significant development time for MVP.

Filament is scoped to the `web` guard and the `users` table only. It is **not** used for clinic staff (doctor/secretary) or patient-facing screens.

## Why Flutter *and* Blade for Clinic Staff & Patients?

Clinic staff and patients both need a polished, app-like experience on the go — hence the Flutter app, which produces both Android and iOS builds from a single codebase, avoiding the need to maintain two separate native codebases during MVP.

At the same time, some clinic staff (e.g., a secretary at a desktop in the clinic) or patients without the app installed benefit from a browser-based alternative. A Blade web dashboard, authenticated through the same `clinic_staff` / `patient` guards as the API, offers that alternative without duplicating business logic — both channels call the same Services and Models.

## Backend Layering

Inside `backend/app/`, business logic is separated from HTTP handling:

- **Controllers** — receive requests, delegate to Services, return responses. Kept thin.
- **Services** — contain the actual business logic. This is where most SRS logic lives. The scheduling side, as specified in [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](./SCHEDULING_ALGORITHM_SPECIFICATION.md) (v5), separates into four responsibilities:
  - **Booking creation** — resolves the patient's identity by phone, determines the booking channel, evaluates capacity, enforces idempotency, claims a position, **assigns the queue number and derives the Expected Time**, and persists the booking. All of it in one transaction under a row lock on the session.
  - **Position allocation** — turns the placement pattern into a concrete position and internal ordering key. Two distinct mechanisms: a slot claim takes an unclaimed position from the pattern (uncapped, bounded by capacity), while a staff-directed booking at a typed time with no unclaimed position at that place is a gap insertion (capped at 3 per gap; a 4th is rejected). *(Spec v10, 2026-10-05: a typed time is located among the appointments **as published** — not mapped onto the planned grid — and an unclaimed position between the neighbours is claimed before any insertion is made; inside a vacated place's window the booking takes that place, inside a live appointment's window it goes right after it; see Scheduling Spec §8.3.)* The sole writer of `queue_number` and `sort_key`. *(Spec v8, 2026-10-05: a no-time booking takes the first empty place — an unclaimed position or a vacated one — and a vacated appointment gives its `queue_number` back to the place; see Scheduling Spec §8.3.2.)*
  - **Session lifecycle** — the explicit staff Start action (rejected before the planned start, idempotent, recording no actor), pause/resume, and derived completion.
  - **Expected Time derivation** — computes Expected Time from the planned start, the consultation duration, the position, and delay (interruptions as a flat term; a late doctor's start delay as a start floor plus promised times stored as `requested_slot_time` — Spec v9, §12.3a). It is never persisted as truth and never moves an appointment earlier.

  > **Removed in Spec v5: the queue run.** An earlier version of this document described a *queue run* — "the one-time event, triggered by session start… Runs as a scheduled process… with lazy execution as a recovery fallback." **That mechanism no longer exists**, and it was never implemented. Numbers are assigned at booking creation, and **no scheduled process may start a session, assign a number, or advance an appointment's status.**
- **Requests** — validate incoming data before it reaches a Controller.
- **Resources** — format outgoing JSON consistently for the Flutter app.
- **Models** — represent database entities (Eloquent ORM).

This separation means business rules (e.g., "how is the next available appointment calculated") live in one testable place, not scattered across Controllers or duplicated between the API and the Blade dashboard.

## API vs Web Routes

- `routes/api.php` — consumed by the Flutter app (clinic staff and patients), stateless, token-based (Sanctum access + refresh tokens, guards `clinic_staff` / `patient`).
- `routes/web.php` — two separate concerns on the same file, kept apart by guard:
  - Filament admin panel (guard `web`, session-based) — system admin only.
  - Blade dashboard for clinic staff and patients (guards `clinic_staff` / `patient`, session-based) — the web alternative to the Flutter app.

All routes, regardless of channel, call into the same Services and Models, avoiding logic duplication across the three guards.

## Why Redis?

Two independent uses:
1. **Cache** — faster reads for static reference data (governorates, specializations, and similar rarely-changing lookups).

   **Availability, capacity counters, queue state, Expected Time, and daily-window open/closed state are never cached.** They change continuously — and the daily window flips closed at the session midpoint — so a stale read would show a patient a session that is no longer bookable, or a queue position that no longer holds. The API contracts state this explicitly; clients re-fetch rather than cache.
2. **Queue** — sending notifications asynchronously (in the background), so the request that triggers them doesn't wait on an external gateway's response time. See **Notifications** below.

## Why Docker?

Ensures every team member (and eventually, the production server) runs the exact same PHP version, extensions, and database version — eliminating "works on my machine" issues.

## Notifications

MedLink sends push notifications to patients and clinic staff via **Firebase Cloud Messaging (FCM)** — the only channel actually delivering today. Full design and the notification catalogue live in [`docs/NOTIFICATION_SYSTEM_PLAN.md`](./NOTIFICATION_SYSTEM_PLAN.md); this is the short version.

The pipeline is a bespoke, config-driven system rather than Laravel's built-in `Notification`/`Notifiable` facility: a committed domain event (`VisitChanged`, `SessionLifecycleChanged`, `CapacityThresholdReached`, `VisitPostponed`, …) is picked up by a listener under `App\Listeners\Notifications\`, which calls `NotificationDispatcher::dispatch()`. That call claims a `notifications` row through a uniquely-indexed `dedupe_key` (so a retried listener or an overlapping scheduler tick cannot double-send), then queues `App\Jobs\SendFcmNotification`, which sends a **data-only** payload (ids and a type, never message prose or patient name) through `FcmChannel` — FCM's HTTP v1 API, authenticated with an OAuth2 service-account JWT (`FcmAccessToken`), never a legacy server key. A handful of purely time-based types (appointment reminders, staff nag notices) have no domain event to hook and are instead driven by three scheduled commands (`routes/console.php`).

`config/notifications.php` is the single place that maps each notification type to its channel(s) — every type resolves to `fcm` today; `sms` is a valid but unconfigured value, so moving a type to SMS later (once a provider is chosen) is a config edit, not a code change. Patients and clinic staff each register their device's FCM token via `POST /api/v1/{patient,staff}/device-tokens`; a token FCM reports dead (`UNREGISTERED`) is deleted immediately, and a stale, unseen-in-60-days token is pruned daily along with notification rows older than 90 days.

**Push (FCM) is not the same thing as the SSE system** used for the live in-app/Blade queue view (`PATIENT_SSE_DOCS.md` / `STAFF_SSE_DOCS.md`): SSE only reaches a client with an open connection and stops the moment it disconnects; FCM is the only channel that reaches a backgrounded or fully-closed app. Several notification types ride the same underlying domain event as an SSE broadcast, but through entirely separate listeners — one firing never implies the other did.

## Data Flow Example: Booking an Appointment

The canonical request/response contracts live in [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) and [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md); the paths below are illustrative of the flow, not a route reference.

1. Patient opens the app (or Blade dashboard) → fetches the doctor/clinic profile and then the availability window.
2. Patient picks an available session → submits a booking request carrying an `Idempotency-Key`.
3. The controller validates the request, then delegates to the booking service.
4. The booking service takes a row lock on the session, then — in one transaction — classifies the channel (`advance`/`daily`) from when the request arrives relative to the daily window, evaluates capacity, claims a position, **assigns the `queue_number` and derives the Expected Time**, and creates the `Visit`. A replayed idempotency key returns the original booking instead of creating a duplicate. Expected Time is a derived value and is still never persisted as truth.
5. Response returned to the client, showing the booking confirmation **with its queue number and expected time**. A patient inserted between two already-numbered appointments is the one case with no number yet. *(Note: there is no "call" step in the operational flow — see [`OPERATIONAL_MODEL_EXAMINE_NOW.md`](./OPERATIONAL_MODEL_EXAMINE_NOW.md). No code path, before or since that change, has assigned this patient a number at any later point either; it stays unassigned, a known open gap against the specification's wording.)* *(v11, 2026-10-05: a patient the secretary examines out of turn — ahead of someone still waiting — gives up their number and place, and the doctor's busy time is reflected at once in the Expected Time of the appointments it overlaps; see [`OPERATIONAL_MODEL_EXAMINE_NOW.md`](./OPERATIONAL_MODEL_EXAMINE_NOW.md) §12.)*
6. Later arrivals are placed without disturbing anyone already numbered: a Daily booking claims the next unclaimed pattern position; a staff-directed booking at a typed time that is located (among the published appointments) between or inside placed appointments, with no unclaimed position there, is a gap insertion, subject to a 3-per-gap cap (Spec v10, §8.3).
7. Separately, when the doctor actually arrives, a clinic employee presses **Start Today's Appointment Session**. This is rejected before the planned start, and it assigns and changes no numbers. Until it happens, patients are told the doctor has not started and see a delay accruing in five-minute steps.
8. A `booking_confirmation` push notification is queued to the patient (see **Notifications** above) — queued, never sent inline, so the booking response never waits on Firebase.

There is **no booking cutoff window** — bookability is governed by the daily-window state and capacity only.

## Admin Deletion

Deleting is a System Admin operation, done only in the Filament panel. It covers doctors, clinics, appointments, specializations, clinic staff accounts and working-hour entries, and it goes through one path:

```
Filament button  ->  App\Filament\Actions\ConfirmedDeleteAction / ConfirmedBulkDeleteAction
                 ->  App\Services\Deletion\<Entity>DeletionService  (one DB transaction)
                 ->  App\Services\Deletion\DeletionPass            (soft or permanent, one shared timestamp)
```

- **Typed confirmation.** The modal asks for the deletion type and for the exact, case-sensitive word `Delete`. Both are validated form fields, checked on the server before the action runs. The stock Filament delete actions are not used anywhere in `app/Filament` — an architecture test forbids them.
- **Two deletion types.** *Recoverable* (the default) stamps `deleted_at` on every row of the cascade with one shared timestamp; *permanent* erases the rows, including ones trashed earlier. There is no restore screen; a recoverable deletion is undone by a database operator, and the shared timestamp identifies exactly one deletion.
- **The cascade is explicit.** A soft delete fires none of the schema's `ON DELETE` rules, so deleting a clinic removes its sessions, appointments, working hours, staff accounts (and their access tokens, refresh tokens and device tokens), patient records and notifications in code, leaf first, one set-based statement per table. Deleting a doctor deletes the doctor's clinics the same way. **Patients are never deleted**; only their link to the clinic is. The `ON DELETE` rules stay as a safety net and the order never relies on them.
- **Appointments.** One in a finished session is plain data. One in a live session is removed as a data removal — its place disappears and the Expected Time of those behind it may recompute earlier — the one bounded exception to the never-earlier rule (Scheduling Spec §11b). The patient in the room is never deleted. A bulk deletion lets the admin choose *finished sessions only* or *all appointments* and always reports what was kept and why.
- **Concurrency.** Clinic row first, then the clinic's sessions in ascending id, which is compatible with the session-first order of booking, status, postponement and lifecycle writes. `SessionProvisioner` takes the clinic lock on its creation path so a request racing a deletion cannot leave a session behind.
- **Logging.** One `admin.deletion` log line with identifiers and counts only — no names, phones or notes. There is no audit table.
- **Never** call `delete()` or `forceDelete()` on a `Clinic` or `Doctor` directly. See `docs/ADMIN_DELETION_PLAN.md`.

## Future Considerations (V1 / V2)

The current structure is designed to extend without major rework:
- New Filament Resources can be added for new system-admin features.
- New API endpoints can be added under `routes/api.php` for features like visit type selection (V1).
- New Blade routes/views can be added for the clinic staff and patient web dashboards as they're built out.
- The Services layer can grow without touching Controllers.
- The notification system can gain new channels (e.g., push notifications) without changing the `notifications` table's core structure.
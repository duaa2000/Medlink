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

A Blade web dashboard for clinic staff (doctor/secretary) is not yet built — it is part of the planned architecture alongside the Flutter app, sharing the same `clinic_staff` guard and the same underlying Services/Models as the mobile app.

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
- **Services** — contain the actual business logic. This is where most SRS logic lives. The scheduling side, as specified in [`SCHEDULING_ALGORITHM_SPECIFICATION.md`](./SCHEDULING_ALGORITHM_SPECIFICATION.md), separates into four responsibilities:
  - **Booking creation** — classifies the booking channel, evaluates capacity, enforces idempotency, and persists the booking **without** assigning a queue number.
  - **Queue run** — the one-time event, triggered by **session start** (independent of the Daily booking window's own state), that orders the collected bookings and assigns queue numbers. Runs as a scheduled process under normal operation, with lazy execution on next read as a recovery fallback only.
  - **Queue ordering / insertion** — two distinct mechanisms: a post-start Daily booking claims the next available slot in the pre-computed distribution pattern (uncapped, bounded by Daily Capacity), while a staff-directed booking at a chosen time is placed via gap-based insertion between two neighbours (capped at 3 per gap; a 4th is rejected).
  - **Expected Time derivation** — computes Expected Time on read from the average consultation duration, the distribution, and accumulated delay. It is never persisted as truth and never moves an appointment earlier.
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

## Notifications (overview — details TBD)

MedLink sends notifications to patients (and, later, staff) through **two channels**:

1. **In-app notifications** — delivered within the Flutter app / Blade dashboard.
2. **SMS** — delivered to the patient's phone number directly.

The `notifications` table already tracks purpose (`reminder`, `confirmation_24h`, `queue_update`, `emergency_notice`, `cancellation`) and timing (`requested_at`), independent of which channel(s) actually deliver it. The specific delivery logic, provider choice for SMS, retry/failure handling, and channel-selection rules per notification purpose have **not been discussed yet** and will be documented separately once decided.

## Data Flow Example: Booking an Appointment

The canonical request/response contracts live in [`PATIENT_API_DOCS.md`](./PATIENT_API_DOCS.md) and [`STAFF_API_DOCS.md`](./STAFF_API_DOCS.md); the paths below are illustrative of the flow, not a route reference.

1. Patient opens the app (or Blade dashboard) → fetches the doctor/clinic profile and then the availability window.
2. Patient picks an available session → submits a booking request carrying an `Idempotency-Key`.
3. The controller validates the request, then delegates to the booking service.
4. The booking service classifies the channel (`advance`/`daily`) from when the request arrives relative to the daily window, evaluates capacity, and creates the `Visit` inside a transaction. **No queue number is assigned, and no fixed clock slot is computed** — Expected Time is derived later, on read. A replayed idempotency key returns the original booking instead of creating a duplicate.
5. Response returned to the client, showing booking confirmation without a queue number.
6. At **session start** — independent of whether the Daily booking window has closed — the queue run assigns queue numbers for the collected bookings. Later arrivals are placed without disturbing anyone already numbered: a patient-created Daily booking claims the next pattern slot; a staff-directed booking is inserted at a chosen time, subject to a 3-per-gap cap.
7. A notification (in-app and/or SMS, per rules to be defined) is queued to confirm the booking.

There is **no booking cutoff window** — bookability is governed by the daily-window state and capacity only.

## Future Considerations (V1 / V2)

The current structure is designed to extend without major rework:
- New Filament Resources can be added for new system-admin features.
- New API endpoints can be added under `routes/api.php` for features like visit type selection (V1).
- New Blade routes/views can be added for the clinic staff and patient web dashboards as they're built out.
- The Services layer can grow without touching Controllers.
- The notification system can gain new channels (e.g., push notifications) without changing the `notifications` table's core structure.
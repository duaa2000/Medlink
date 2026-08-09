# MedLink — Architecture

This document explains the high-level architecture of the MedLink system and the reasoning behind key technical decisions.

## System Overview

MedLink consists of three client-facing interfaces sharing one backend:

┌─────────────────┐ ┌──────────────────┐
│ Flutter App │ │ Filament Admin │
│ (Patient) │ │ (Secretary, web) │
└────────┬─────────┘ └────────┬──────────┘
│ REST API (JSON) │ Livewire (server-rendered)
│ │
└───────────┬────────────┘
│
┌───────▼────────┐
│ Laravel App │
│ (Services / │
│ Models) │
└───────┬────────┘
│
┌────────────┼────────────┐
│ │
┌─────▼─────┐ ┌──────▼─────┐
│ MySQL │ │ Redis │
│ (data) │ │ (cache/queue)│
└────────────┘ └─────────────┘

## Why a Monorepo?

Backend, and mobile app live in a single Git repository. At MVP stage, this keeps Docker configuration, documentation, and coordination in one place. Splitting into separate repositories can happen later if the team grows or release cycles diverge.

## Why Laravel + Filament (instead of a separate admin frontend)?

The secretary dashboard (schedule setup, queue management, appointment list) is a classic CRUD-heavy admin interface. Filament provides ready-made tables, forms, and filters on top of Laravel, avoiding the need to hand-build these screens — saving significant development time for MVP.

The patient-facing experience, by contrast, is a custom mobile app (Flutter), since patients need a polished, app-like experience — not an admin panel.

## Why Flutter for the patient app?

A single Flutter codebase produces both Android and iOS apps, avoiding the need to maintain two separate native codebases during MVP.

## Backend Layering

Inside `backend/app/`, business logic is separated from HTTP handling:

- **Controllers** — receive requests, delegate to Services, return responses. Kept thin.
- **Services** — contain the actual business logic (e.g., `BookingService` calculates the next available slot, `QueueService` computes queue position). This is where most SRS logic lives.
- **Requests** — validate incoming data before it reaches a Controller.
- **Resources** — format outgoing JSON consistently for the Flutter app.
- **Models** — represent database entities (Eloquent ORM).

This separation means business rules (e.g., "how is the next available appointment calculated") live in one testable place, not scattered across Controllers.

## API vs Web Routes

- `routes/api.php` — consumed only by the Flutter app. Stateless, token-based (or OTP-based) authentication.
- `routes/web.php` + Filament — consumed by browsers (secretary login, admin dashboard). Session-based authentication.

Both routes call into the same Services and Models, avoiding logic duplication.

## Why Redis?

Two independent uses:
1. **Cache** — faster reads for frequently accessed data (e.g., doctor's schedule).
2. **Queue** — sending OTP SMS messages happens asynchronously (in the background), so the patient's login request doesn't wait on the SMS gateway's response time.

## Why Docker?

Ensures every team member (and eventually, the production server) runs the exact same PHP version, extensions, and database version — eliminating "works on my machine" issues.

## Data Flow Example: Booking an Appointment

1. Patient opens the app → Flutter calls `GET /api/doctors` → returns doctor list (via `DoctorResource`).
2. Patient selects "nearest available slot" → Flutter calls `POST /api/bookings`.
3. `BookingController` validates the request (`StoreBookingRequest`), then delegates to `BookingService`.
4. `BookingService` calculates the slot, checks for conflicts (double-booking prevention, per NFR 4.3), and creates the `Appointment` record.
5. Response returned to Flutter via `AppointmentResource`, showing booking confirmation.

## Future Considerations (V1 / V2)

The current structure is designed to extend without major rework:
- New Filament Resources can be added for new secretary features (e.g., custom date settings — V2).
- New API endpoints can be added under `routes/api.php` for features like visit type selection (V1).
- The Services layer can grow without touching Controllers.
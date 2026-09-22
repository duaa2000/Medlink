# MedLink

A medical appointment booking and queue tracking system, built for clinics and their patients.

## Overview

MedLink allows patients to search for doctors, book appointments, and track their position in the clinic's waiting queue in real time. Clinic staff (doctors and secretaries) manage the doctor's schedule, daily appointment queue, and booking settings through their own dashboard.

The system serves **three user types**, each with its own login and access channel(s):

- **System Admin** — manages platform-wide reference data (clinics, doctors, specializations, etc.) via the **Filament admin panel** (web only).
- **Clinic Staff** (doctor / secretary) — manages schedules, the daily queue, and bookings, via the **Flutter app or a Blade web dashboard**.
- **Patient** — books appointments and tracks queue position, via the **Flutter app or a Blade web dashboard**.

This repository contains the full MVP (Minimum Viable Product) implementation, covering:
- Patient mobile app (Flutter) and web dashboard (Blade)
- Clinic staff mobile app (Flutter) and web dashboard (Blade)
- System admin panel (Filament)
- Backend API (Laravel)

The system also plans to notify patients through two channels — in-app notifications and SMS — with the delivery rules to be documented separately.

See [`docs/`](./docs) for detailed documentation.

## Tech Stack

| Layer | Technology |
|---|---|
| Backend / API | Laravel 13 (PHP 8.3) |
| System Admin Dashboard | Filament (Livewire) |
| Clinic Staff & Patient Web Dashboard | Blade |
| Mobile App (Clinic Staff & Patient) | Flutter |
| Database | MySQL 8 |
| Cache / Queue | Redis |
| Web Server | Nginx |
| Environment | Docker + Docker Compose |

## Project Structure

medlink/
├── backend/ # Laravel application (API + Filament + Blade)
├── mobile/ # Flutter application (clinic staff & patient app)
├── docker/ # Docker configuration (PHP, Nginx)
├── docs/ # Project documentation
├── docker-compose.yml
└── README.md

## Quick Start

```bash
# 1. Clone the repository
git clone <repository-url>
cd medlink

# 2. Set up environment
cd backend && cp .env.example .env && cd ..

# 3. Start Docker containers
docker compose up -d --build

# 4. Install dependencies and set up the database
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate

# 5. Build frontend assets
docker compose exec app npm install && docker compose exec app npm run build
```

The app will be available at `http://localhost:8000`.

For full setup instructions and troubleshooting, see [`docs/SETUP.md`](./docs/SETUP.md).

## Documentation

| Document | Description |
|---|---|
| [`docs/SETUP.md`](./docs/SETUP.md) | Step-by-step local setup guide |
| [`docs/ARCHITECTURE.md`](./docs/ARCHITECTURE.md) | System architecture, user types, and design decisions |
| [`docs/PATIENT_API_DOCS.md`](./docs/PATIENT_API_DOCS.md) | Patient-facing API contract for the Flutter app |
| [`docs/STAFF_API_DOCS.md`](./docs/STAFF_API_DOCS.md) | Clinic-staff API contract |
| [`docs/SCHEDULING_ALGORITHM_SPECIFICATION.md`](./docs/SCHEDULING_ALGORITHM_SPECIFICATION.md) | Approved scheduling rules — queue ordering, distribution, Expected Time |
| [`docs/OPERATIONAL_MODEL_EXAMINE_NOW.md`](./docs/OPERATIONAL_MODEL_EXAMINE_NOW.md) | The "Examine now" operational model — replaces the old call step |
| `docs/MedLink_Booking_Policy.docx` | Booking, capacity, and queue domain policy |

## Project Scope

This MVP covers the core booking and queue-tracking flow only. Additional features (doctor photos, visit type selection, custom date settings, notification-channel rules, etc.) are planned for V1 and V2.

Explicitly **out of MVP scope**: time zones beyond date interpretation, breaks within a session, provider-unavailability windows, and any behavior based on `no_show_score` (reserved and entirely unused). See the scheduling specification §19.

## License

Internal project — not licensed for public distribution.
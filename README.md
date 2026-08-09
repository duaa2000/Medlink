# MedLink

A medical appointment booking and queue tracking system, built for clinics and their patients.

## Overview

MedLink allows patients to search for doctors, book appointments, and track their position in the clinic's waiting queue in real time. Clinic secretaries manage the doctor's schedule, daily appointment queue, and booking settings through a dedicated dashboard.

This repository contains the full MVP (Minimum Viable Product) implementation, covering:
- Patient mobile app (Flutter)
- Secretary dashboard (Filament admin panel + Blade)
- Backend API (Laravel)

See [`docs/`](./docs) for detailed documentation.

## Tech Stack

| Layer | Technology |
|---|---|
| Backend / API | Laravel 13 (PHP 8.3) |
| Admin Dashboard | Filament (Livewire) |
| Mobile App | Flutter |
| Database | MySQL 8 |
| Cache / Queue | Redis |
| Web Server | Nginx |
| Environment | Docker + Docker Compose |

## Project Structure

medlink/
├── backend/ # Laravel application (API + Filament + Blade)
├── mobile/ # Flutter application (patient app)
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
| [`docs/ARCHITECTURE.md`](./docs/ARCHITECTURE.md) | System architecture and design decisions |
| [`docs/API.md`](./docs/API.md) | API endpoints reference for the Flutter app |
| [`CONTRIBUTING.md`](./CONTRIBUTING.md) | Branching strategy and contribution guidelines |

## Project Scope

This MVP covers the core booking and queue-tracking flow only. Additional features (doctor photos, visit type selection, custom date settings, etc.) are planned for V1 and V2 — see the SRS document for the full roadmap.

## License

Internal project — not licensed for public distribution.
# MedLink — Setup Guide

This guide walks you through setting up the MedLink project locally using Docker, from a clean clone to a running application.

## Prerequisites

Before you start, make sure you have the following installed on your machine:

- **Docker Desktop** (includes Docker Compose) — [Download here](https://www.docker.com/products/docker-desktop)
- **Git**
- **Flutter SDK** (only needed if you're working on the mobile app) — [Install guide](https://docs.flutter.dev/get-started/install)

> ⚠️ If you previously used Laragon, XAMPP, or any local PHP/MySQL server, stop all its services (or uninstall it) before continuing. Running them alongside Docker will cause port conflicts (3306, 80, 8080).

## 1. Clone the repository

```bash
git clone <repository-url>
cd medlink
```


The default values in `.env` are already configured to match the Docker services (MySQL, Redis). You shouldn't need to change anything for local development.

## 3. Build and start the containers

From the project root (not inside `backend/`):

```bash
```

This will:
- Build the PHP/Laravel image (`app`)
- Pull and start MySQL, Redis, Nginx, and phpMyA
- Start everything in the background (`-d` flag)

First build may take a few minutes. Check that all containers are running:

```bash
docker compose ps
```

You should see 5 services: `app`, `nginx`, `mysql`, `redis`, `phpmyadmin` — all with status `Up`.

## 4. Install PHP dependencies

```bash
docker compose exec app composer install
```

## 5. Generate the application key

```bash
docker compose exec app php artisan key:generate
```

## 6. Run database migrations

```bash
docker compose exec app php artisan migrate
```

To also seed sample data (optional, useful for testing):

```bash
docker compose exec app php artisan db:seed
```

## 7. Install and build frontend assets (for Filament and the Blade dashboard)

```bash
docker compose exec app npm install
docker compose exec app npm run build
```

## 8. Access the application

MedLink has three user types, each with its own login and access point:

| Service | URL | Used by |
|---|---|---|
| Laravel app / API | http://localhost:8000 | Flutter app (clinic staff & patient), Blade views |
| Filament admin panel | http://localhost:8000/admin | **System admin only** |
| Clinic staff & patient web dashboard (Blade) | *not yet built — planned* | Clinic staff / patient, as a web alternative to the Flutter app |
| phpMyAdmin | http://localhost:8080 | Database GUI (user: `medlink_user`, password: `medlink_pass`) |
| MySQL (external tools) | `127.0.0.1:3306` | For MySQL Workbench or similar |

> Note: `/admin` is the **System Admin** panel (Filament) only — it is not used by doctors, secretaries, or patients. Those user types authenticate through separate guards (`clinic_staff` / `patient`) and will get their own Blade routes once that dashboard is built; in the meantime they use the Flutter app.

## Common commands

```bash
# Stop all containers
docker compose down

# Stop and remove volumes (⚠️ deletes database data)
docker compose down -v

# View logs for a specific service
docker compose logs -f app

# Run any artisan command
docker compose exec app php artisan <command>

# Access the app container shell
docker compose exec app bash
```

## Running the Flutter app

The Flutter app runs outside Docker, directly on your machine or emulator. It is used by both clinic staff (doctor/secretary) and patients — the app determines which experience to show based on the authenticated guard (`clinic_staff` or `patient`).

```bash
cd mobile
flutter pub get
flutter run
```

Make sure the API base URL in the Flutter app config points to:
http://localhost:8000/api

> If testing on a physical device or emulator, `localhost` may not work — use your machine's local IP address instead (e.g., `http://192.168.1.10:8000/api`).

## Troubleshooting

**Port already in use error**
Another service (Laragon, XAMPP, local MySQL) is likely using the same port. Stop it, or change the port mapping in `docker-compose.yml`.

**"Connection refused" when accessing the app**
Wait a few seconds after `docker compose up` — MySQL takes time to initialize on first run. Check with `docker compose logs mysql`.

**Changes to PHP code not reflecting**
Make sure the `backend` folder is correctly mounted as a volume in `docker-compose.yml`. Restart the `app` container: `docker compose restart app`.
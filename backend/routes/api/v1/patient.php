<?php

use App\Http\Controllers\Api\V1\Patient\AvailabilityController;
use App\Http\Controllers\Api\V1\Patient\DeviceTokenController;
use App\Http\Controllers\Api\V1\Patient\NotificationController;
use App\Http\Controllers\Api\V1\Patient\ProfileController;
use App\Http\Controllers\Api\V1\Patient\RealtimeTicketController;
use App\Http\Controllers\Api\V1\Patient\VisitController;
use Illuminate\Support\Facades\Route;

Route::get('/me', [ProfileController::class, 'show'])->name('me');

Route::patch('/me', [ProfileController::class, 'update'])
    ->middleware('throttle:api-write')
    ->name('me.update');

Route::get('/clinics/{clinic}/availability', [AvailabilityController::class, 'index'])
    ->whereNumber('clinic')
    ->name('clinics.availability');

Route::get('/clinics/{clinic}/availability/{date}', [AvailabilityController::class, 'show'])
    ->whereNumber('clinic')
    ->name('clinics.availability.show');

Route::get('/visits', [VisitController::class, 'index'])->name('visits.index');

Route::get('/visits/{visit}', [VisitController::class, 'show'])
    ->whereNumber('visit')
    ->name('visits.show');

Route::post('/visits/{visit}/cancel', [VisitController::class, 'cancel'])
    ->whereNumber('visit')
    ->middleware('throttle:api-write')
    ->name('visits.cancel');

// Booking creation (Scheduling Spec 4). Idempotent: a mobile client that times
// out mid-booking cannot tell whether the booking landed, so retrying the same
// key must return the original rather than create a second one (17).
Route::post('/visits', [VisitController::class, 'store'])
    ->middleware(['throttle:api-write', 'idempotent'])
    ->name('visits.store');

// NOTIFICATION_SYSTEM_PLAN.md §3.5 — registers this patient's FCM device
// token. No `idempotent` middleware: the write is an upsert keyed on the token
// itself, so a retry is already indistinguishable from the original (§3.5).
Route::post('/device-tokens', [DeviceTokenController::class, 'store'])
    ->middleware('throttle:api-write')
    ->name('device-tokens.store');

// PATIENT_SSE_DOCS.md §5.1 — mints the single-use ticket the stream endpoint
// (routes/api/v1/patient-events.php) accepts in place of a bearer token.
// Behind the normal patient guard, unlike the stream endpoint itself.
Route::post('/events/ticket', [RealtimeTicketController::class, 'store'])
    ->middleware('throttle:api-write')
    ->name('events.ticket');

// NOTIFICATION_SYSTEM_PLAN.md §3.6 — read-only history of what the FCM
// dispatcher has recorded. Same guard-agnostic controller already mounted
// for the Blade UI at routes/web/patient-api.php; mirrored here for mobile
// parity (mobile had no way to fetch notification history at all).
Route::get('/notifications', [NotificationController::class, 'index'])
    ->middleware('throttle:api-read')
    ->name('notifications.index');

<?php

use App\Http\Controllers\Api\V1\Patient\AvailabilityController;
use App\Http\Controllers\Api\V1\Patient\NotificationController;
use App\Http\Controllers\Api\V1\Patient\ProfileController;
use App\Http\Controllers\Api\V1\Patient\RealtimeTicketController;
use App\Http\Controllers\Api\V1\Patient\VisitController;
use App\Http\Controllers\Api\V1\Public\DiscoveryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Session-authenticated JSON API for the patient Blade UI
|--------------------------------------------------------------------------
|
| Same-origin AJAX endpoints for resources/views/patient/*. These re-mount
| the existing Api\V1\Patient and Api\V1\Public\Discovery controllers
| unmodified — every one of them resolves the acting patient through
| $request->user() / auth()->user() rather than a hardcoded guard, so they
| behave identically under this cookie/session-authenticated group as they
| do under the Sanctum-token group in routes/api/v1/patient.php. This is
| the CLAUDE.md §5 rule in practice: Blade and the API share one Service
| layer, not a parallel implementation.
|
| Loaded from routes/web.php, so the 'web' middleware group (session, CSRF)
| already applies; only auth:patient_web + patient.verified are added here.
*/

// Public discovery — same controller the Flutter app's /api/v1 routes use,
// no session required. Kept under patient/api/* (rather than reusing the
// /api/v1/* path directly) so the Blade UI never depends on CORS or on a
// second base URL.
Route::middleware('throttle:api-public')->group(function () {
    Route::get('/doctors', [DiscoveryController::class, 'doctors'])->name('doctors.index');
    Route::get('/doctors/{doctor}', [DiscoveryController::class, 'doctor'])
        ->whereNumber('doctor')
        ->name('doctors.show');
    Route::get('/governorates', [DiscoveryController::class, 'governorates'])->name('governorates.index');
    Route::get('/specializations', [DiscoveryController::class, 'specializations'])->name('specializations.index');
});

Route::middleware(['auth:patient_web', 'patient.verified'])->group(function () {
    Route::get('/me', [ProfileController::class, 'show'])->middleware('throttle:api-read')->name('me');
    Route::patch('/me', [ProfileController::class, 'update'])
        ->middleware('throttle:api-write')
        ->name('me.update');

    Route::get('/clinics/{clinic}/availability', [AvailabilityController::class, 'index'])
        ->whereNumber('clinic')
        ->middleware('throttle:api-read')
        ->name('clinics.availability');
    Route::get('/clinics/{clinic}/availability/{date}', [AvailabilityController::class, 'show'])
        ->whereNumber('clinic')
        ->middleware('throttle:api-read')
        ->name('clinics.availability.show');

    Route::get('/visits', [VisitController::class, 'index'])->middleware('throttle:api-read')->name('visits.index');
    Route::get('/visits/{visit}', [VisitController::class, 'show'])
        ->whereNumber('visit')
        ->middleware('throttle:api-read')
        ->name('visits.show');
    Route::post('/visits/{visit}/cancel', [VisitController::class, 'cancel'])
        ->whereNumber('visit')
        ->middleware('throttle:api-write')
        ->name('visits.cancel');
    Route::post('/visits', [VisitController::class, 'store'])
        ->middleware(['throttle:api-write', 'idempotent'])
        ->name('visits.store');

    Route::post('/events/ticket', [RealtimeTicketController::class, 'store'])
        ->middleware('throttle:api-write')
        ->name('events.ticket');

    // Not part of the documented PATIENT_API_DOCS.md contract yet — added for
    // the Blade "الإشعارات" page only. Read-only history of what the FCM
    // dispatcher has recorded (NOTIFICATION_SYSTEM_PLAN.md §3.6); no title/body
    // text is persisted anywhere, so NotificationResource derives a label from
    // `purpose` rather than exposing stored copy that doesn't exist.
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->middleware('throttle:api-read')
        ->name('notifications.index');
});

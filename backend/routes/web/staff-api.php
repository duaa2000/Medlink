<?php

use App\Http\Controllers\Api\V1\Staff\AvailableSlotsController;
use App\Http\Controllers\Api\V1\Staff\ClinicPatientController;
use App\Http\Controllers\Api\V1\Staff\ClinicSettingsController;
use App\Http\Controllers\Api\V1\Staff\NotificationController;
use App\Http\Controllers\Api\V1\Staff\RealtimeTicketController;
use App\Http\Controllers\Api\V1\Staff\ScheduleTemplateController;
use App\Http\Controllers\Api\V1\Staff\SessionController;
use App\Http\Controllers\Api\V1\Staff\VisitController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Session-authenticated JSON API for the clinic-staff Blade UI
|--------------------------------------------------------------------------
|
| Same-origin AJAX endpoints for resources/views/staff/*. These re-mount the
| existing Api\V1\Staff controllers unmodified — every one of them resolves
| the acting staff member through $request->user() rather than a hardcoded
| guard, and every staff policy types its actor as Authenticatable, so they
| behave identically under this cookie/session-authenticated group as they do
| under the Sanctum-token group in routes/api/v1/staff.php. This is the
| CLAUDE.md §5 rule in practice: Blade and the API share one Service layer,
| not a parallel implementation.
|
| Loaded from routes/web.php, so the 'web' middleware group (session, CSRF)
| already applies; only auth:staff_web is added here.
|
| Reads carry throttle:api-read, which routes/api/v1/staff.php does not: a
| browser tab polls every 15 seconds as an SSE fallback and can hold several
| tabs open, where the Flutter client makes one call per user action.
|
| No route here is reachable by a Sanctum token, and no /api/* staff route is
| reachable by this session cookie — tests/Feature/Web/StaffWebApiGuardTest.
*/

Route::middleware(['auth:staff_web', 'throttle:api-read'])->group(function () {
    Route::get('/me', [ClinicSettingsController::class, 'me'])->name('me');

    // {clinic} must be the caller's own clinic; ClinicPolicy enforces it. The
    // segment is descriptive, never authoritative.
    Route::get('/clinics/{clinic}/settings', [ClinicSettingsController::class, 'show'])
        ->whereNumber('clinic')
        ->name('clinic.settings.show');

    Route::get('/schedule-templates', [ScheduleTemplateController::class, 'index'])
        ->name('schedule-templates.index');

    // Materializes the session from its weekly template when the date is
    // covered and has none yet (STAFF_API_DOCS.md §7.1), which is how every
    // screen here reaches a day by date alone.
    Route::get('/sessions/by-date/{date}', [SessionController::class, 'showByDate'])
        ->name('sessions.by-date');

    Route::get('/sessions/{sessionVisit}', [SessionController::class, 'show'])
        ->whereNumber('sessionVisit')
        ->name('sessions.show');

    // THE endpoint for a session's patient bookings.
    Route::get('/sessions/{sessionVisit}/visits', [SessionController::class, 'visits'])
        ->whereNumber('sessionVisit')
        ->name('sessions.visits.index');

    // Scheduling Spec v12: the times the add-patient screen offers.
    Route::get('/sessions/{sessionVisit}/available-slots', AvailableSlotsController::class)
        ->whereNumber('sessionVisit')
        ->name('sessions.available-slots');

    Route::get('/patients', [ClinicPatientController::class, 'index'])->name('patients.index');

    Route::get('/patients/{clinicPatient}', [ClinicPatientController::class, 'show'])
        ->whereNumber('clinicPatient')
        ->name('patients.show');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');
});

Route::middleware(['auth:staff_web', 'throttle:api-write'])->group(function () {
    Route::patch('/clinics/{clinic}/settings', [ClinicSettingsController::class, 'update'])
        ->whereNumber('clinic')
        ->name('clinic.settings.update');

    Route::post('/schedule-templates', [ScheduleTemplateController::class, 'store'])
        ->name('schedule-templates.store');

    Route::patch('/schedule-templates/{scheduleTemplate}', [ScheduleTemplateController::class, 'update'])
        ->whereNumber('scheduleTemplate')
        ->name('schedule-templates.update');

    Route::delete('/schedule-templates/{scheduleTemplate}', [ScheduleTemplateController::class, 'destroy'])
        ->whereNumber('scheduleTemplate')
        ->name('schedule-templates.destroy');

    // Spec §7.6: the explicit confirmation that the doctor has arrived. The
    // idempotency key is optional — the transition is idempotent in its own
    // right — but supplying one replays the original response exactly.
    Route::post('/sessions/{sessionVisit}/start', [SessionController::class, 'start'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.start');

    Route::post('/sessions/{sessionVisit}/visits', [SessionController::class, 'storeVisit'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.visits.store');

    Route::post('/sessions/{sessionVisit}/pause', [SessionController::class, 'pause'])
        ->whereNumber('sessionVisit')->name('sessions.pause');

    Route::post('/sessions/{sessionVisit}/resume', [SessionController::class, 'resume'])
        ->whereNumber('sessionVisit')->name('sessions.resume');

    Route::post('/sessions/{sessionVisit}/postpone', [SessionController::class, 'postpone'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.postpone');

    Route::post('/sessions/{sessionVisit}/cancel-day', [SessionController::class, 'cancelDay'])
        ->whereNumber('sessionVisit')->name('sessions.cancel-day');

    Route::patch('/visits/{visit}/status', [VisitController::class, 'updateStatus'])
        ->whereNumber('visit')->name('visits.status');

    Route::post('/visits/{visit}/examine-now', [VisitController::class, 'examineNow'])
        ->whereNumber('visit')->name('visits.examine-now');

    Route::post('/visits/{visit}/cancel', [VisitController::class, 'cancel'])
        ->whereNumber('visit')->name('visits.cancel');

    // STAFF_API_DOCS.md §8.3. No idempotency key: this corrects existing
    // state rather than creating anything, and the confirm_relink exchange
    // is its own safeguard against a double-submit doing something new.
    Route::post('/visits/{visit}/correct-identity', [VisitController::class, 'correctIdentity'])
        ->whereNumber('visit')->name('visits.correct-identity');

    // STAFF_SSE_DOCS.md §5.1. Minted here with the session cookie, then spent
    // on the canonical GET /api/v1/staff/events?ticket=... — EventSource
    // cannot send an Authorization header, and the stream endpoint itself is
    // not re-mounted, so there is exactly one stream URL across all clients.
    Route::post('/events/ticket', [RealtimeTicketController::class, 'store'])
        ->name('events.ticket');
});

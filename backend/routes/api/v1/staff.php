<?php

use App\Http\Controllers\Api\V1\Staff\AvailableSlotsController;
use App\Http\Controllers\Api\V1\Staff\ClinicPatientController;
use App\Http\Controllers\Api\V1\Staff\ClinicSettingsController;
use App\Http\Controllers\Api\V1\Staff\DeviceTokenController;
use App\Http\Controllers\Api\V1\Staff\NotificationController;
use App\Http\Controllers\Api\V1\Staff\RealtimeTicketController;
use App\Http\Controllers\Api\V1\Staff\ScheduleTemplateController;
use App\Http\Controllers\Api\V1\Staff\SessionController;
use App\Http\Controllers\Api\V1\Staff\VisitController;
use Illuminate\Support\Facades\Route;

Route::get('/me', [ClinicSettingsController::class, 'me'])->name('me');

// {clinic} must be the caller's own clinic; ClinicPolicy enforces it. The
// segment is descriptive, never authoritative.
Route::get('/clinics/{clinic}/settings', [ClinicSettingsController::class, 'show'])
    ->whereNumber('clinic')
    ->name('clinic.settings.show');

Route::patch('/clinics/{clinic}/settings', [ClinicSettingsController::class, 'update'])
    ->whereNumber('clinic')
    ->middleware('throttle:api-write')
    ->name('clinic.settings.update');

Route::get('/schedule-templates', [ScheduleTemplateController::class, 'index'])
    ->name('schedule-templates.index');

Route::middleware('throttle:api-write')->group(function (): void {
    Route::post('/schedule-templates', [ScheduleTemplateController::class, 'store'])
        ->name('schedule-templates.store');

    Route::patch('/schedule-templates/{scheduleTemplate}', [ScheduleTemplateController::class, 'update'])
        ->whereNumber('scheduleTemplate')
        ->name('schedule-templates.update');

    Route::delete('/schedule-templates/{scheduleTemplate}', [ScheduleTemplateController::class, 'destroy'])
        ->whereNumber('scheduleTemplate')
        ->name('schedule-templates.destroy');
});

// One session for one date at the caller's clinic. Replaces the old
// `GET /sessions?date=` collection: staff work a single day at a time, so the
// date belongs in the path and the answer is the session itself.
//
// Registered before the id route for readability; they cannot collide, since
// `{sessionVisit}` is constrained to digits and this path has two segments.
Route::get('/sessions/by-date/{date}', [SessionController::class, 'showByDate'])
    ->name('sessions.by-date');

// Retained for an already-known id: it is how the queue screen reloads its
// header, and the only way to reach a clinic's second sitting on a date.
Route::get('/sessions/{sessionVisit}', [SessionController::class, 'show'])
    ->whereNumber('sessionVisit')
    ->name('sessions.show');

// THE endpoint for a session's patient bookings.
Route::get('/sessions/{sessionVisit}/visits', [SessionController::class, 'visits'])
    ->whereNumber('sessionVisit')
    ->name('sessions.visits.index');

// Scheduling Spec v12: the times a staff booking can take, for the employee to
// choose from. Read-only and derived — nothing is reserved; the booking
// (`slot_key` on POST /sessions/{id}/visits) rechecks the chosen place under
// the session lock.
Route::get('/sessions/{sessionVisit}/available-slots', AvailableSlotsController::class)
    ->whereNumber('sessionVisit')
    ->name('sessions.available-slots');

Route::middleware('throttle:api-write')->group(function (): void {
    // Spec §7.6: the explicit confirmation that the doctor has arrived. No
    // scheduled process may perform it, so there is no counterpart anywhere else.
    // Spec 17 covers Start as well as booking creation. The key is optional
    // here: the transition is idempotent in its own right (7.6), so a repeat
    // without one is already safe. Supplying one additionally replays the exact
    // original response rather than recomputing it.
    Route::post('/sessions/{sessionVisit}/start', [SessionController::class, 'start'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.start');

    // Spec 9 / US-S14-S16. Idempotent: a retry after a timeout must not add
    // the same walk-in twice.
    Route::post('/sessions/{sessionVisit}/visits', [SessionController::class, 'storeVisit'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.visits.store');

    Route::post('/sessions/{sessionVisit}/pause', [SessionController::class, 'pause'])
        ->whereNumber('sessionVisit')->name('sessions.pause');

    Route::post('/sessions/{sessionVisit}/resume', [SessionController::class, 'resume'])
        ->whereNumber('sessionVisit')->name('sessions.resume');

    // 7.7. Idempotent because the different-day path creates bookings in the
    // target session: a retry after a timeout must not move the same patient
    // twice. The same-day path is refused at the service layer pending a
    // specification decision (11a.1 versus 12.4).
    Route::post('/sessions/{sessionVisit}/postpone', [SessionController::class, 'postpone'])
        ->middleware('idempotent')
        ->whereNumber('sessionVisit')->name('sessions.postpone');

    Route::post('/sessions/{sessionVisit}/cancel-day', [SessionController::class, 'cancelDay'])
        ->whereNumber('sessionVisit')->name('sessions.cancel-day');

    Route::patch('/visits/{visit}/status', [VisitController::class, 'updateStatus'])
        ->whereNumber('visit')->name('visits.status');

    // Replaces the removed "call" step. Makes {visit} the session's current
    // patient; refuses with CURRENT_PATIENT_EXISTS if another visit already is,
    // unless confirm_end_current is sent, and with SESSION_ACTIVATION_REQUIRED
    // if the session has not started or is paused, unless
    // confirm_session_activation is sent. A patient who goes ahead of others
    // releases their place and number (Scheduling Spec v11 §10).
    Route::post('/visits/{visit}/examine-now', [VisitController::class, 'examineNow'])
        ->whereNumber('visit')->name('visits.examine-now');

    Route::post('/visits/{visit}/cancel', [VisitController::class, 'cancel'])
        ->whereNumber('visit')->name('visits.cancel');

    // Appointments/queue screen only — corrects a mistyped phone (and
    // optionally the attendee name) on one visit. A relink onto a different,
    // existing patient is never applied on the first call; see
    // CorrectVisitIdentityRequest and VisitIdentityCorrectionService.
    Route::post('/visits/{visit}/correct-identity', [VisitController::class, 'correctIdentity'])
        ->whereNumber('visit')->name('visits.correct-identity');
});

Route::get('/patients', [ClinicPatientController::class, 'index'])->name('patients.index');

Route::get('/patients/{clinicPatient}', [ClinicPatientController::class, 'show'])
    ->whereNumber('clinicPatient')
    ->name('patients.show');

// NOTIFICATION_SYSTEM_PLAN.md §3.5 — registers this staff member's FCM device
// token. Upsert keyed on the token, so no idempotency key is needed.
Route::post('/device-tokens', [DeviceTokenController::class, 'store'])
    ->middleware('throttle:api-write')
    ->name('device-tokens.store');

// Read-only history of what the FCM dispatcher has recorded for this staff
// member (NOTIFICATION_SYSTEM_PLAN.md §3.6). No title or body text is
// persisted anywhere, so NotificationResource derives a label from `purpose`.
// Mounted here as well as in routes/web/staff-api.php, so the Flutter app and
// the Blade dashboard read one endpoint rather than two parallel ones.
Route::get('/notifications', [NotificationController::class, 'index'])
    ->name('notifications.index');

// STAFF_SSE_DOCS.md §5.1 — mints the single-use ticket the stream endpoint
// (routes/api/v1/staff-events.php) accepts in place of a bearer token.
// Behind the normal staff guard, unlike the stream endpoint itself.
Route::post('/events/ticket', [RealtimeTicketController::class, 'store'])
    ->middleware('throttle:api-write')
    ->name('events.ticket');

/*
|--------------------------------------------------------------------------
| Absent by design
|--------------------------------------------------------------------------
|
| No manual session completion. A session reaches `completed` only by
| derivation, once none of its appointments is waiting or active — see
| SessionLifecycleService::completeIfFinished(). The planned end_time is never
| a deadline (Spec §15). SessionVisitPolicy::complete() denies unconditionally.
|
| No timed-interruption route: unnecessary rather than deferred. pause and
| resume already bound an interruption and their elapsed time is its duration
| (Spec §14.2).
|
| Tests assert every one of these routes is absent, so the deferral is
| enforced rather than merely intended.
|
*/

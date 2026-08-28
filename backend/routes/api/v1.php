<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| Everything here uses the standard envelope (App\Http\Responses\ApiResponse)
| and the scoped exception renderer registered in bootstrap/app.php. The legacy
| /api/* auth endpoints deliberately live outside this prefix and keep their
| flat payloads.
|
| Conventions applied throughout:
|   - role-scoped guards only, never auth:sanctum;
|   - ->whereNumber() on every id;
|   - ->scopeBindings() on nested groups, so a cross-parent id 404s before any
|     policy runs;
|   - controllers only, never closures, so route:cache keeps working.
|
*/

Route::middleware('throttle:api-public')
    ->name('public.')
    ->group(base_path('routes/api/v1/public.php'));

Route::prefix('patient')
    ->middleware(['auth:patient', 'patient.verified'])
    ->name('patient.')
    ->group(base_path('routes/api/v1/patient.php'));

Route::prefix('staff')
    ->middleware('auth:staff')
    ->name('staff.')
    ->group(base_path('routes/api/v1/staff.php'));

// SSE stream endpoints. Deliberately outside auth:patient/auth:staff — see
// each file's own header comment and PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md
// §4. Route names stay unique (events.stream vs. events.ticket above) despite
// sharing the 'patient.'/'staff.' name prefix.
Route::prefix('patient')
    ->name('patient.')
    ->group(base_path('routes/api/v1/patient-events.php'));

Route::prefix('staff')
    ->name('staff.')
    ->group(base_path('routes/api/v1/staff-events.php'));

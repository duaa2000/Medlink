<?php

use App\Http\Controllers\Api\V1\Patient\EventStreamController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Patient SSE stream — deliberately unauthenticated at the route level
|--------------------------------------------------------------------------
|
| No auth:patient / patient.verified here. Browser EventSource cannot send an
| Authorization header, so this endpoint authenticates via the single-use
| ticket in the query string instead (PATIENT_SSE_DOCS.md §4/§5.2). The
| ticket is minted only from an already-authenticated request
| (POST /api/v1/patient/events/ticket, in patient.php, under the normal
| guard) and is validated and consumed inside EventStreamController itself.
|
| This is the one deliberate exception to "every protected route names a
| role-scoped guard" (tests/Feature/Api/RouteGuardArchitectureTest.php) —
| allowlisted there with the same rationale.
|
*/

Route::get('/events', [EventStreamController::class, 'stream'])
    ->middleware('throttle:api-read')
    ->name('events.stream');

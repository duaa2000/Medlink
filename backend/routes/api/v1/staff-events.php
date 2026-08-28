<?php

use App\Http\Controllers\Api\V1\Staff\EventStreamController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Staff SSE stream — deliberately unauthenticated at the route level
|--------------------------------------------------------------------------
|
| No auth:staff here. Browser EventSource cannot send an Authorization
| header, so this endpoint authenticates via the single-use ticket in the
| query string instead (STAFF_SSE_DOCS.md §4/§5.2). The ticket is minted only
| from an already-authenticated request (POST /api/v1/staff/events/ticket, in
| staff.php, under the normal guard), carries the staff member's own
| clinic_id baked in at mint time, and is validated and consumed inside
| EventStreamController itself.
|
| This is the one deliberate exception to "every protected route names a
| role-scoped guard" (tests/Feature/Api/RouteGuardArchitectureTest.php) —
| allowlisted there with the same rationale.
|
*/

Route::get('/events', [EventStreamController::class, 'stream'])
    ->middleware('throttle:api-read')
    ->name('events.stream');

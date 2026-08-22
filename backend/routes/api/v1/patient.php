<?php

use App\Http\Controllers\Api\V1\Patient\AvailabilityController;
use App\Http\Controllers\Api\V1\Patient\ProfileController;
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

// Booking creation is deliberately absent. Scheduling Spec §5 requires an
// unassigned queue_number state and §8.2 an internal ordering key, both of which
// need schema work that §19 excludes from the approved pass; the idempotency-key
// contract (§17) is also still UNRESOLVED. VisitPolicy::create denies the
// ability, and a test asserts no such route exists.

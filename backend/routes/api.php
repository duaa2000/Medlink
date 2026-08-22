<?php

use App\Http\Controllers\Api\Auth\TokenController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\Patient\AuthController as PatientAuthController;
use App\Http\Controllers\Api\Staff\AuthController as StaffAuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Legacy authentication API
|--------------------------------------------------------------------------
|
| These endpoints predate the /api/v1 envelope. Their flat response payloads
| are a published contract (see docs/API_patient _login_Documentation.md and
| docs/API_staff_clinic_login_DOCS) and are locked by
| tests/Feature/Api/LegacyAuthContractTest.php. Do not envelope them.
|
| Guards are role-scoped: `auth:sanctum` resolves to the guard Sanctum injects
| with a null provider, which accepts a token belonging to ANY tokenable model —
| so a clinic-staff token could read a patient endpoint and vice versa. Every
| protected route below names the guard whose provider it actually wants.
|
*/

// Versioned API. Everything under here uses the standard envelope; the legacy
// endpoints below deliberately do not.
Route::prefix('v1')->name('api.v1.')->group(base_path('routes/api/v1.php'));

Route::post('/auth/refresh', [TokenController::class, 'refresh'])
    ->middleware('throttle:10,1');

// Both principal types may end their own session. Multi-guard middleware tries
// each in order and calls Auth::shouldUse() on the winner, so $request->user()
// resolves correctly inside the controller.
Route::middleware('auth:patient,staff')->group(function () {
    Route::post('/auth/logout', [TokenController::class, 'logout']);

    Route::get('/user', MeController::class);
});

Route::prefix('patient')->group(function () {
    Route::post('/auth/request-otp', [PatientAuthController::class, 'requestOtp']);
    Route::post('/auth/verify-otp', [PatientAuthController::class, 'verifyOtp']);

    Route::middleware('auth:patient')->group(function () {
        Route::get('/me', MeController::class);
    });
});

Route::prefix('staff')->group(function () {
    Route::post('/auth/login', [StaffAuthController::class, 'login'])
        ->middleware('throttle:5,1');

    Route::middleware('auth:staff')->group(function () {
        Route::get('/me', MeController::class);
    });
});

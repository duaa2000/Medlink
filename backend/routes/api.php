<?php

use App\Http\Controllers\Api\Auth\TokenController;
use App\Http\Controllers\Api\Patient\AuthController as PatientAuthController;
use App\Http\Controllers\Api\Staff\AuthController as StaffAuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/auth/refresh', [TokenController::class, 'refresh'])
    ->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [TokenController::class, 'logout']);

    Route::get('/user', function (Request $request) {
        return $request->user();
    });
});

Route::prefix('patient')->group(function () {
    Route::post('/auth/request-otp', [PatientAuthController::class, 'requestOtp']);
    Route::post('/auth/verify-otp', [PatientAuthController::class, 'verifyOtp']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', fn () => request()->user());
    });
});

Route::prefix('staff')->group(function () {
    Route::post('/auth/login', [StaffAuthController::class, 'login'])
        ->middleware('throttle:5,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', fn () => request()->user());
    });
});

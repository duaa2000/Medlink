<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Patient\AuthController as PatientAuthController;


Route::prefix('patient')->group(function () {
    Route::post('/auth/request-otp', [PatientAuthController::class, 'requestOtp']);
    Route::post('/auth/verify-otp', [PatientAuthController::class, 'verifyOtp']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', fn () => request()->user());
    });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

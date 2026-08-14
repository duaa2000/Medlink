<?php

use App\Http\Controllers\Web\Patient\AuthController as PatientWebAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', [PatientWebAuthController::class, 'showLoginForm'])->name('login');

Route::prefix('patient')->name('patient.')->group(function () {
    Route::get('/login', [PatientWebAuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login/request-otp', [PatientWebAuthController::class, 'requestOtp'])->name('request-otp');
    Route::post('/login/verify-otp', [PatientWebAuthController::class, 'verifyOtp'])->name('verify-otp');

    Route::middleware('auth:patient_web')->group(function () {
        Route::get('/dashboard', [PatientWebAuthController::class, 'dashboard'])->name('dashboard');
        Route::post('/logout', [PatientWebAuthController::class, 'logout'])->name('logout');
    });
});

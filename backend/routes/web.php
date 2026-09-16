<?php

use App\Http\Controllers\Web\HomeController;
use App\Http\Controllers\Web\Patient\AuthController as PatientWebAuthController;
use App\Http\Controllers\Web\Patient\PageController as PatientWebPageController;
use App\Http\Controllers\Web\Staff\AuthController as StaffWebAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/login', [PatientWebAuthController::class, 'showLoginForm'])->name('login');

Route::prefix('patient')->name('patient.')->group(function () {
    Route::get('/login', [PatientWebAuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login/request-otp', [PatientWebAuthController::class, 'requestOtp'])->name('request-otp');
    Route::post('/login/verify-otp', [PatientWebAuthController::class, 'verifyOtp'])->name('verify-otp');

    Route::middleware('auth:patient_web')->group(function () {
        Route::get('/dashboard', [PatientWebAuthController::class, 'dashboard'])->name('dashboard');
        Route::post('/logout', [PatientWebAuthController::class, 'logout'])->name('logout');

        Route::get('/book/{clinic}', [PatientWebPageController::class, 'book'])
            ->whereNumber('clinic')
            ->name('book');
        Route::get('/appointments/{visit}/confirmed', [PatientWebPageController::class, 'confirmed'])
            ->whereNumber('visit')
            ->name('confirmed');
        Route::get('/queue/{visit}', [PatientWebPageController::class, 'queue'])
            ->whereNumber('visit')
            ->name('queue');
        Route::get('/track', [PatientWebPageController::class, 'track'])->name('track');
        Route::get('/profile', [PatientWebPageController::class, 'profile'])->name('profile');
        Route::get('/notifications', [PatientWebPageController::class, 'notifications'])->name('notifications');
    });
});

// Session-authenticated JSON API for the patient Blade UI — see the file for
// why this re-mounts Api\V1\Patient controllers instead of duplicating them.
Route::prefix('patient/api')->name('patient.api.')
    ->group(base_path('routes/web/patient-api.php'));

Route::prefix('staff')->name('staff.')->group(function () {
    Route::get('/login', [StaffWebAuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [StaffWebAuthController::class, 'login'])
        ->middleware('throttle:5,1')
        ->name('login.attempt');

    Route::middleware('auth:staff_web')->group(function () {
        Route::get('/dashboard', [StaffWebAuthController::class, 'dashboard'])->name('dashboard');
        Route::post('/logout', [StaffWebAuthController::class, 'logout'])->name('logout');
    });
});

<?php

use App\Http\Controllers\Api\V1\Public\DiscoveryController;
use Illuminate\Support\Facades\Route;

// Reference data. Safe for clients to cache for the app session.
Route::get('/governorates', [DiscoveryController::class, 'governorates'])->name('governorates.index');
Route::get('/specializations', [DiscoveryController::class, 'specializations'])->name('specializations.index');

Route::get('/doctors', [DiscoveryController::class, 'doctors'])->name('doctors.index');

// The consolidated public profile: the doctor plus every clinic they practise
// at. This replaced the separate clinic index and clinic-detail endpoints, which
// no longer exist — a clinic always belongs to exactly one doctor, so the doctor
// is the entry point for public browsing.
Route::get('/doctors/{doctor}', [DiscoveryController::class, 'doctor'])
    ->whereNumber('doctor')
    ->name('doctors.show');

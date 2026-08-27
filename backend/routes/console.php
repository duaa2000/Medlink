<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('patients:prune-unverified')->daily();

// Spec 17: keys are retained 24 hours. Hourly rather than daily so the table
// never holds much more than the window itself.
Schedule::command('idempotency:prune-expired')->hourly();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

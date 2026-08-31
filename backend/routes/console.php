<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('patients:prune-unverified')->daily();

// Spec 17: keys are retained 24 hours. Hourly rather than daily so the table
// never holds much more than the window itself.
Schedule::command('idempotency:prune-expired')->hourly();

// NOTIFICATION_SYSTEM_PLAN.md §3.4 — the three time-based notifications, which
// have no domain event to hang off because nothing happens: the reminder is due
// because the clock moved, not because anybody acted.
//
// Each cadence matches the repeat interval the catalogue specifies, so a tick
// either finds a newly-due case or moves an existing one into its next bucket.
// All three are notification-only and mutate no domain state; in particular,
// nothing here starts a session or closes a consultation (Scheduling Spec §7.6).
//
// withoutOverlapping, because a slow run must not be joined by the next tick and
// race it on the same dedupe keys.
Schedule::command('notifications:send-appointment-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('notifications:check-sessions-not-started')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('notifications:check-open-consultations')
    ->cron('*/7 * * * *')
    ->withoutOverlapping();

// §3.7 — retention. Daily, like the other prune commands: the windows are 90
// and 60 days, so nothing is gained by running it more often.
Schedule::command('notifications:prune-old')
    ->daily()
    ->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

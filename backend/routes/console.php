<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('patients:prune-unverified')->daily();

// Spec 17: keys are retained 24 hours. Hourly rather than daily so the table
// never holds much more than the window itself.
Schedule::command('idempotency:prune-expired')->hourly();

// Scheduling Spec §15 (amended) — the clock-triggered half of session
// completion: catches a session whose work finished before its planned end,
// where no further appointment write is left to re-trigger the derivation
// once the clock catches up. See CompleteFinishedSessions's own docblock for
// why this is a separate, narrowly-scoped job rather than folded into an
// existing one — no other per-minute "sweep active sessions" job exists in
// this codebase today.
Schedule::command('sessions:complete-finished')
    ->everyMinute()
    ->withoutOverlapping();

// PATIENT_SSE_DOCS.md §7.2 / STAFF_SSE_DOCS.md §7.4 — the periodic trigger
// for two derived-on-read, never-written values (the pre-start delay, §12.3a,
// and the cascading model's live in-progress-overrun term, §12.2a) that
// otherwise have no database commit, and therefore no event, to ride. Every
// minute, matching the literal "minute by minute" requirement behind the
// in-progress-overrun feature; read-only, and a no-op for any session whose
// broadcastable value has not actually changed since the last tick — see
// BroadcastLiveDelayTicks's own docblock.
Schedule::command('sessions:broadcast-live-delay-ticks')
    ->everyMinute()
    // Expires the overlap lock itself after 1 minute rather than leaving it at
    // the default 24 hours — a run that somehow never finishes must not be
    // able to block every future tick indefinitely. `Event` has no generic
    // process-timeout method; this is the scheduler's own equivalent.
    ->withoutOverlapping(1);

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

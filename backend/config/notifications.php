<?php

// NOTIFICATION_SYSTEM_PLAN.md §3.1 — the one place that decides which channels
// carry which notification. Read only through App\Enums\NotificationType, so no
// service, listener or notification class ever names a channel itself.
return [

    /*
    |--------------------------------------------------------------------------
    | Channel map
    |--------------------------------------------------------------------------
    |
    | Keyed by App\Enums\NotificationType. Every type is Firebase-only today,
    | which is the current product direction, not a structural limit: moving a
    | type to SMS (or to both) later is an edit to its line here and nothing
    | else. `sms` is already a valid value in App\Enums\NotificationChannel and
    | in the `notifications.channel` column — what is missing is a channel
    | implementation and a provider, both deliberately deferred (§7.2).
    |
    | A type mapped to an empty array is never delivered anywhere, which is why
    | none is.
    |
    */

    'channels' => [
        // Patient-facing (§2.1).
        'booking_confirmation' => ['fcm'],
        'appointment_reminder' => ['fcm'],
        'appointment_reminder_30m' => ['fcm'],
        'appointment_reminder_24h' => ['fcm'],
        'delay_notice' => ['fcm'],
        'emergency_notice' => ['fcm'],
        'cancellation' => ['fcm'],
        'postponement' => ['fcm'],
        'schedule_template_change' => ['fcm'],
        'identity_correction' => ['fcm'],

        // Staff-facing (§2.2).
        'staff_consultation_open' => ['fcm'],
        'staff_session_not_started' => ['fcm'],
        'staff_patient_cancelled' => ['fcm'],
        'staff_capacity_reached' => ['fcm'],
        'staff_postponement' => ['fcm'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging
    |--------------------------------------------------------------------------
    |
    | `credentials` is a filesystem path to the Google service-account JSON —
    | never the key material itself, and never committed. An environment with
    | no credentials configured is a supported state: sends are recorded as
    | `fcm_not_configured` rather than throwing, so a deployment without
    | Firebase still books, cancels and runs sessions normally.
    |
    */

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS_PATH'),
        'timeout' => (int) env('FCM_TIMEOUT_SECONDS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention and pruning (§3.7)
    |--------------------------------------------------------------------------
    |
    | Adopted defaults, stated in config so adjusting them is not a code change.
    | A notification row is soft-deleted after `notification_retention_days`;
    | a device token whose `last_seen_at` is older than
    | `stale_device_token_days` is deleted outright, on the assumption the
    | installation is gone. Consumed by the Phase 4 pruning job.
    |
    */

    'notification_retention_days' => (int) env('NOTIFICATION_RETENTION_DAYS', 90),

    'stale_device_token_days' => (int) env('STALE_DEVICE_TOKEN_DAYS', 60),

];

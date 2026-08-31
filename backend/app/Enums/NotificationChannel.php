<?php

namespace App\Enums;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.1 — the delivery channels the system can be
 * configured to use.
 *
 * `Sms` exists as a value on purpose while no SMS channel ships: the config map
 * and the `notifications.channel` column both accept it, so adding SMS later is
 * a config change plus one channel class, with no edit to any event, listener,
 * service or notification definition (§7.2). Nothing resolves it today —
 * config maps every type to `fcm` alone — and no provider is selected.
 *
 * OTP is not delivered through this enum. It keeps its own existing path (§6).
 */
enum NotificationChannel: string
{
    case Fcm = 'fcm';
    case Sms = 'sms';
}

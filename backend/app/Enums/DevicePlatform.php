<?php

namespace App\Enums;

/**
 * The platforms a registered device token may belong to
 * (NOTIFICATION_SYSTEM_PLAN.md §3.5).
 *
 * `Web` covers the Blade dashboards' browser tokens. It is listed here because
 * the column allows it; in-tab delivery to those dashboards rides the existing
 * SSE stream instead (§5.2), so a web token is accepted and stored but is not
 * what keeps a dashboard up to date.
 */
enum DevicePlatform: string
{
    case Android = 'android';
    case Ios = 'ios';
    case Web = 'web';
}

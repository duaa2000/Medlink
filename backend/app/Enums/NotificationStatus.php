<?php

namespace App\Enums;

/**
 * Delivery state of one `notifications` row (NOTIFICATION_SYSTEM_PLAN.md §3.6).
 *
 * `Failed` covers the ordinary, expected outcomes described in §5.3 —
 * `no_token` for a recipient with no registered device, `token_invalid` for one
 * FCM has rejected — as well as a genuine send error. It records that this
 * notification did not reach the device; it does not imply a system fault.
 */
enum NotificationStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
}

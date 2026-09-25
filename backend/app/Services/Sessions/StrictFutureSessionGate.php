<?php

namespace App\Services\Sessions;

use App\Models\SessionVisit;
use Carbon\CarbonImmutable;

/**
 * The single date boundary for the 2026-09-24 template-edit amendment.
 *
 * A session is eligible only when its local session date is strictly greater
 * than today in the clinic timezone. Today's session is excluded even when it
 * has not started and even when it has no bookings.
 */
class StrictFutureSessionGate
{
    public function allows(SessionVisit $session, ?CarbonImmutable $now = null): bool
    {
        $timezone = $session->clinic?->timezone ?: config('app.timezone');
        $now ??= CarbonImmutable::now($timezone);

        $sessionDate = CarbonImmutable::parse(substr((string) $session->session_date, 0, 10), $timezone)
            ->startOfDay();

        return $sessionDate->greaterThan($now->setTimezone($timezone)->startOfDay());
    }
}

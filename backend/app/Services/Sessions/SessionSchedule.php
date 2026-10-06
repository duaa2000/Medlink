<?php

namespace App\Services\Sessions;

use App\Enums\SessionDay;
use Carbon\CarbonImmutable;

/**
 * Composes a session's stored date and time-of-day into a real moment.
 *
 * `session_date` is a DATE and `start_time`/`end_time` are SQL TIMEs, held as
 * strings on purpose: the API renders them as `YYYY-MM-DD` and `HH:MM`, and a
 * datetime cast on a TIME column would attach today's date rather than the
 * session's. Combining them is therefore a deliberate step, and it must happen
 * in the **clinic's** timezone — a clinic east or west of the server would
 * otherwise gain or lose a day at the boundary.
 *
 * Pure: no I/O and no ambient clock.
 */
class SessionSchedule
{
    public function plannedStartAt(string $sessionDate, string $startTime, ?string $timezone): CarbonImmutable
    {
        return $this->composedAt($sessionDate, $startTime, $timezone);
    }

    public function plannedEndAt(string $sessionDate, string $endTime, ?string $timezone): CarbonImmutable
    {
        return $this->composedAt($sessionDate, $endTime, $timezone);
    }

    /**
     * Whether a session date is in the past, today or ahead, judged on the
     * clinic's calendar day rather than the server's.
     */
    public function dayOf(string $sessionDate, ?string $timezone, CarbonImmutable $now): SessionDay
    {
        $zone = $timezone ?: config('app.timezone');

        $date = CarbonImmutable::parse(substr($sessionDate, 0, 10), $zone);
        $today = $now->setTimezone($zone)->startOfDay();

        return match (true) {
            $date->lessThan($today) => SessionDay::Past,
            $date->greaterThan($today) => SessionDay::Future,
            default => SessionDay::Today,
        };
    }

    private function composedAt(string $date, string $time, ?string $timezone): CarbonImmutable
    {
        // Times arrive as either `H:i` or `H:i:s` depending on whether they came
        // from a request or straight from the column.
        $normalized = strlen($time) === 5 ? $time.':00' : $time;

        return CarbonImmutable::parse(
            substr($date, 0, 10).' '.substr($normalized, 0, 8),
            $timezone ?: config('app.timezone'),
        );
    }
}

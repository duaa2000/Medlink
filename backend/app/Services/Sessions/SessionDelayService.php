<?php

namespace App\Services\Sessions;

use App\Models\SessionVisit;
use Carbon\CarbonImmutable;

/**
 * Scheduling Spec §12.3a — the delay that accrues while the doctor has not
 * arrived.
 *
 * §12.2 detects delay from consultations finishing late, and §14.2 from a
 * session-wide pause. Neither can express the commonest delay of all: the
 * planned start has passed and nobody has begun. There is no consultation to
 * slip and no pause to measure, yet every patient in the session is already
 * being kept waiting.
 *
 * Pure: no I/O, no storage, no ambient clock. While a session is unstarted the
 * value is derived on read and nothing is written; it is persisted exactly once,
 * when staff start the session.
 */
class SessionDelayService
{
    /**
     * Spec §12.3a. Floor, not ceiling: the delay is reported only once it has
     * genuinely elapsed, so a patient is never told the doctor is five minutes
     * late one second past the hour.
     */
    public const STEP_MINUTES = 5;

    /**
     * Minutes of delay to show while the session has not been started.
     *
     * 0-4 elapsed reports 0, 5-9 reports 5, 10-14 reports 10, and so on. The
     * result is monotonically non-decreasing in `$now`, which is what keeps
     * §12.6 satisfied while it accrues.
     */
    public function preStartDelayMinutes(CarbonImmutable $plannedStart, CarbonImmutable $now): int
    {
        if ($now->lessThanOrEqualTo($plannedStart)) {
            return 0;
        }

        $elapsedMinutes = intdiv($now->getTimestamp() - $plannedStart->getTimestamp(), 60);

        return intdiv($elapsedMinutes, self::STEP_MINUTES) * self::STEP_MINUTES;
    }

    /**
     * The delay frozen into the session when staff start it (Spec §7.6).
     *
     * Frozen at the **last step the patients were actually shown**, not at the
     * exact elapsed interval: a start at 09:07 against a 09:00 planned start
     * freezes 5 minutes, not 7. Nothing published to a patient moves at the
     * instant of starting, and the residual is not discarded — it surfaces once,
     * as ordinary slip on the first consultation (§12.2), so it is neither lost
     * nor counted twice.
     *
     * Returned in seconds because that is the column's unit; the arithmetic
     * above is in whole minutes throughout.
     */
    public function frozenDelaySeconds(CarbonImmutable $plannedStart, CarbonImmutable $startedAt): int
    {
        return $this->preStartDelayMinutes($plannedStart, $startedAt) * 60;
    }

    /**
     * Minutes of delay already frozen into a started session.
     *
     * The stored accumulator is in seconds because later scheduling logic
     * needs that precision; the patient-facing state reports whole minutes.
     */
    public function startedDelayMinutes(int $accumulatedDelaySeconds): int
    {
        return intdiv(max(0, $accumulatedDelaySeconds), 60);
    }

    /**
     * Build the patient-facing state from the session's operational facts.
     *
     * @return array{doctor_started: bool, delay_minutes: int, message: string}
     */
    public function patientState(
        SessionVisit $session,
        CarbonImmutable $plannedStart,
        ?CarbonImmutable $now = null,
    ): array {
        $started = $session->actual_started_at !== null;
        $now ??= CarbonImmutable::now();

        return [
            'doctor_started' => $started,
            'delay_minutes' => $started
                ? $this->startedDelayMinutes((int) $session->accumulated_delay_seconds)
                : $this->preStartDelayMinutes($plannedStart, $now),
            'message' => $started
                ? 'بدأ الطبيب باستقبال المرضى.'
                : 'لم يبدأ الطبيب باستقبال المرضى بعد.',
        ];
    }

    /**
     * Spec §12.2 — how late a consultation finished against what the schedule
     * assumed for it.
     *
     * **Only when positive.** A consultation that finishes early contributes
     * nothing: it does not reduce `Δ` and it pulls nobody forward (§12.3). At
     * most it means the next patient is seen at the time already published to
     * them rather than later. Clamping here is what keeps `Δ` monotonically
     * non-decreasing, which is in turn what mechanically guarantees the
     * never-earlier rule (§12.6).
     */
    public function slipSeconds(CarbonImmutable $assumedEnd, CarbonImmutable $actualEnd): int
    {
        return max(0, $actualEnd->getTimestamp() - $assumedEnd->getTimestamp());
    }

    /**
     * Spec §14.2 — an interruption's duration, measured between the two
     * deliberate staff actions that bound it.
     *
     * A direct measurement of pause and resume, not an estimate and not a
     * number typed in by the employee. Kept separate from §12.2's slip
     * detection: the two are independent sources feeding the same accumulator,
     * never alternative ways of computing one delay, so an interruption is
     * never also inferred a second time from the following consultation.
     */
    public function interruptionSeconds(CarbonImmutable $pausedAt, CarbonImmutable $resumedAt): int
    {
        return max(0, $resumedAt->getTimestamp() - $pausedAt->getTimestamp());
    }
}

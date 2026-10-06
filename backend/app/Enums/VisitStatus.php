<?php

namespace App\Enums;

/**
 * The appointment lifecycle states, and which of them are finished.
 *
 * This distinction is the single input to automatic session completion, so it
 * lives in one authoritative place rather than being restated as a string array
 * in each service that needs it.
 *
 * **Non-terminal** means the clinic still has work to do for that patient — the
 * appointment is waiting or in progress. **Terminal** means the appointment has
 * reached a final outcome and will not be worked again.
 *
 * `DEFERRED` is deliberately non-terminal. Scheduling Spec §10 defines it as
 * "turn passed, patient present and waiting": the patient is physically at the
 * clinic expecting to be seen, so a session holding a deferred appointment is
 * emphatically not finished. Treating it as terminal would complete a session
 * out from under a waiting patient.
 */
enum VisitStatus: string
{
    case Booked = 'booked';
    case Called = 'called';
    case InProgress = 'in_progress';
    case Deferred = 'deferred';
    case Completed = 'completed';
    case NoShow = 'no_show';
    case Cancelled = 'cancelled';

    /**
     * Waiting or active — the clinic still owes this patient a consultation.
     *
     * @return list<string>
     */
    public static function nonTerminal(): array
    {
        return [
            self::Booked->value,
            self::Called->value,
            self::InProgress->value,
            self::Deferred->value,
        ];
    }

    /**
     * Waiting for their turn — the statuses an appointment can be examined
     * from. `called` is a legacy source only: no code path produces it any more
     * (docs/OPERATIONAL_MODEL_EXAMINE_NOW.md), but a row already in it still
     * waits like the others.
     *
     * @return list<string>
     */
    public static function waiting(): array
    {
        return [
            self::Booked->value,
            self::Deferred->value,
            self::Called->value,
        ];
    }

    /**
     * Finished — a final outcome has been recorded.
     *
     * @return list<string>
     */
    public static function terminal(): array
    {
        return [
            self::Completed->value,
            self::NoShow->value,
            self::Cancelled->value,
        ];
    }

    /**
     * Statuses in which the appointment has left its place (Scheduling Spec
     * §8.3.2, v8). The row stays as a record and keeps its `sort_key` as the
     * memory of where it sat, but it no longer holds the place's number and no
     * longer counts as the place's occupant.
     *
     * `is_live`'s generated-column definition (migration 2026_09_20_000001)
     * excludes exactly these two statuses; the two must change together.
     *
     * @return list<string>
     */
    public static function vacating(): array
    {
        return [
            self::Cancelled->value,
            self::NoShow->value,
        ];
    }

    public function isTerminal(): bool
    {
        return in_array($this->value, self::terminal(), true);
    }

    public function isNonTerminal(): bool
    {
        return ! $this->isTerminal();
    }
}

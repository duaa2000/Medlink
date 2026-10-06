<?php

namespace App\Enums;

/**
 * Which of the selected appointments an admin bulk deletion may remove.
 *
 * `FinishedSessionsOnly` touches nothing that is still part of a live queue;
 * `All` also removes appointments of an `open` or `paused` session, which is the
 * admin exception of Scheduling Spec §11b (the place disappears and the Expected
 * Time of those behind it may recompute earlier).
 */
enum VisitDeletionScope: string
{
    case FinishedSessionsOnly = 'finished';
    case All = 'all';

    public function includesLiveSessions(): bool
    {
        return $this === self::All;
    }

    public function label(): string
    {
        return match ($this) {
            self::FinishedSessionsOnly => 'Finished sessions only',
            self::All => 'All appointments',
        };
    }
}

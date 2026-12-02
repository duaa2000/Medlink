<?php

namespace App\Services\Deletion;

/**
 * What an appointment deletion did, in the numbers an admin needs to trust it.
 *
 * A bulk deletion never skips anything silently: whatever was kept is counted
 * with its reason, and the summary says so.
 */
final readonly class VisitDeletionResult
{
    public function __construct(
        public int $deleted,
        public int $deletedInLiveSessions,
        public int $keptBecauseSessionIsOpen,
        public int $keptBecausePatientIsInTheRoom,
    ) {}

    public function kept(): int
    {
        return $this->keptBecauseSessionIsOpen + $this->keptBecausePatientIsInTheRoom;
    }

    public function summary(): string
    {
        $parts = [];

        if ($this->deleted === 0) {
            $parts[] = 'Nothing was deleted.';
        } else {
            $parts[] = sprintf(
                'Deleted %d %s%s.',
                $this->deleted,
                $this->deleted === 1 ? 'appointment' : 'appointments',
                $this->deletedInLiveSessions > 0 ? sprintf(' (%d in live sessions)', $this->deletedInLiveSessions) : '',
            );
        }

        if ($this->keptBecauseSessionIsOpen > 0) {
            $parts[] = sprintf('Kept %d: their session is still open.', $this->keptBecauseSessionIsOpen);
        }

        if ($this->keptBecausePatientIsInTheRoom > 0) {
            $parts[] = sprintf('Kept %d: the patient is in the room.', $this->keptBecausePatientIsInTheRoom);
        }

        return implode(' ', $parts);
    }
}

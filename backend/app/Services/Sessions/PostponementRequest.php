<?php

namespace App\Services\Sessions;

use App\Models\ClinicStaff;

/**
 * One postponement to perform, as the domain sees it.
 *
 * Mirrors BookingRequest: the HTTP layer resolves the route model and the
 * actor, and hands the service one value rather than a request object, so the
 * rules can be exercised without a request cycle.
 *
 * `targetSessionId` is the same-day / different-day discriminator, exactly as
 * in the contract (STAFF_API_DOCS.md §7.7) — its absence means "later within
 * this session".
 */
final class PostponementRequest
{
    public const MODE_SINGLE = 'single';

    public const MODE_GROUP = 'group';

    public function __construct(
        public readonly int $sourceSessionId,
        public readonly string $mode,
        public readonly ClinicStaff $staff,
        public readonly ?int $visitId = null,
        public readonly ?string $fromTime = null,
        public readonly ?string $toTime = null,
        public readonly ?int $targetSessionId = null,
        public readonly ?string $targetTime = null,
        public readonly ?int $shiftMinutes = null,
        public readonly bool $confirm = false,
        public readonly bool $confirmOverCapacity = false,
        // Spec §8.4a (v7, proposed), same-day path only — accepts the
        // alternative proposed for a target_time/shift_minutes-derived time
        // overtaken by schedule drift.
        public readonly bool $confirmScheduleDrift = false,
    ) {}

    public function isGroup(): bool
    {
        return $this->mode === self::MODE_GROUP;
    }

    public function isDifferentDay(): bool
    {
        return $this->targetSessionId !== null;
    }

    /**
     * The `session_adjustments.action` this postponement records.
     *
     * Both values already exist in the enum and neither has ever been written,
     * so no migration is involved (Spec §20.4).
     */
    public function adjustmentAction(): string
    {
        return $this->isGroup() ? 'postpone_day' : 'postpone_selected';
    }
}

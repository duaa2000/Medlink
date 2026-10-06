<?php

namespace App\Services\Sessions;

use App\Models\ClinicStaff;
use Carbon\CarbonImmutable;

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
        // Spec §8.4–§8.5 — accepts a placement that differs from the
        // target_time/shift_minutes-derived time (an extra appointment, a
        // spaced-out gap insertion, an Advance appointment past the planned end).
        public readonly bool $confirmScheduleDrift = false,
        // Spec §7.7 — different-day path only: accepts an Advance booking past
        // the target's quota.
        public readonly bool $confirmAdvanceQuota = false,
        // The `placement_time` the confirmation was shown for.
        public readonly ?CarbonImmutable $confirmedPlacementTime = null,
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

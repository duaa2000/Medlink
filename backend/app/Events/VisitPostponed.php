<?php

namespace App\Events;

use App\Models\Visit;

/**
 * A postponement (Scheduling Spec §11a) was published for one appointment —
 * NOTIFICATION_SYSTEM_PLAN.md §2 P9 / S5 (deferral lifted by product
 * decision).
 *
 * The one new event this feature introduces, for the same reason
 * CapacityThresholdReached was: no existing event carries what a postponement
 * notice needs together. `VisitChanged('postponed', ...)` names only the
 * source appointment, and a same-day move's `VisitChanged('booked', ...)`
 * names only the replacement — neither on its own is "this appointment moved
 * to that one."
 *
 * Dispatched once per affected appointment from
 * PostponementService::publish(), which already runs after the owning
 * transaction has committed (see that method's own docblock for why it is
 * not a DB::afterCommit() callback) — so a listener here can treat both
 * visits as committed fact.
 *
 * `expectedTime` is the value PostponementService::record() already computed
 * with a fresh ExpectedTimeResolver for the *new* appointment; reused rather
 * than recomputed, for the same staleness reason RealtimeNotifier documents.
 */
final class VisitPostponed
{
    public function __construct(
        public readonly Visit $sourceVisit,
        public readonly Visit $newVisit,
        public readonly bool $isDifferentDay,
        public readonly ?string $expectedTime,
    ) {}
}

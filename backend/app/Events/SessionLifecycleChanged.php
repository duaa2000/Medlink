<?php

namespace App\Events;

use App\Models\SessionVisit;

/**
 * A session moved through a lifecycle transition (STAFF_SSE_DOCS.md §7.2).
 *
 * Staff-channel only — there is no patient-facing equivalent. A transition
 * that shifts a patient's own Expected Time reaches them instead as
 * SessionQueueRecalculated, which is what a patient actually cares about.
 */
final class SessionLifecycleChanged
{
    /**
     * @param  'started'|'paused'|'resumed'|'completed'|'cancelled'  $transition
     */
    public function __construct(
        public readonly SessionVisit $session,
        public readonly string $transition,
    ) {}
}

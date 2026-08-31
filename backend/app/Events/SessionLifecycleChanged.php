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
     * @param  list<int>  $affectedPatientIds  Patients who still had a live
     *                                         appointment when the transition happened.
     *
     * Carried on the event because it cannot be recovered afterwards:
     * `cancelDay` cancels every waiting appointment *inside* its transaction,
     * so by the time a listener runs — always after commit — the rows no longer
     * say who was waiting, only that they are now cancelled, which is
     * indistinguishable from a patient who had cancelled hours earlier.
     *
     * Empty for transitions that strand nobody, and empty by default so the
     * existing SSE listener and every existing caller are unaffected
     * (NOTIFICATION_SYSTEM_PLAN.md §2.3).
     */
    public function __construct(
        public readonly SessionVisit $session,
        public readonly string $transition,
        public readonly array $affectedPatientIds = [],
    ) {}
}

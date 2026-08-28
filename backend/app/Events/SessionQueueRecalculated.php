<?php

namespace App\Events;

use App\Models\SessionVisit;

/**
 * One or more appointments in a session had their Expected Time recalculated
 * as a side effect of another change — a booking, a status transition, or a
 * session lifecycle action (PATIENT_SSE_DOCS.md §7.2, STAFF_SSE_DOCS.md §7.3).
 *
 * `changes` holds only the appointments whose Expected Time actually changed
 * (App\Services\Realtime\RealtimeNotifier::queueMayHaveShifted) — never the
 * whole session, and never dispatched at all when nothing changed.
 */
final class SessionQueueRecalculated
{
    /**
     * @param  list<array{visit_id: int, patient_id: int, expected_time: ?string}>  $changes
     */
    public function __construct(
        public readonly SessionVisit $session,
        public readonly array $changes,
    ) {}
}

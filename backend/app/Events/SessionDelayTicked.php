<?php

namespace App\Events;

use App\Models\SessionVisit;

/**
 * A session's live, derived-on-read delay indicator advanced by a whole step,
 * purely by the passage of wall-clock time — no mutation happened
 * (STAFF_SSE_DOCS.md §7.4).
 *
 * **Staff-channel only, deliberately** — mirrors `SessionLifecycleChanged`'s
 * own reasoning exactly. `delay_minutes` (`SessionVisitResource`) is a
 * staff-facing figure today; nothing in the Patient API exposes a session-level
 * delay indicator, only a patient's own `expected_time` (`VisitResource`). A
 * patient-relevant change reaches them as `SessionQueueRecalculated` instead,
 * which is what this event's own dispatcher (`BroadcastLiveDelayTicks`) uses
 * for the case that actually moves a patient's own `expected_time` — the
 * in-progress-overrun case. This event exists for the other case: the
 * pre-start delay (Spec §12.3a), which never touches any `expected_time` at
 * all while the session remains unstarted, and so has no other way to reach a
 * connected client in real time.
 *
 * Dispatched only when `delay_minutes` has actually changed since the last
 * tick — never a repeat of an unchanged value (see the dispatching command's
 * own docblock for how that is tracked).
 */
final class SessionDelayTicked
{
    public function __construct(
        public readonly SessionVisit $session,
        public readonly int $delayMinutes,
    ) {}
}

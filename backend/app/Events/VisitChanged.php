<?php

namespace App\Events;

use App\Models\Visit;

/**
 * An appointment was booked, changed status, or was cancelled — by the
 * patient themselves or by clinic staff (PATIENT_SSE_DOCS.md §7.1,
 * STAFF_SSE_DOCS.md §7.1).
 *
 * Dispatched only from App\Services\Realtime\RealtimeNotifier, itself called
 * only from inside `DB::afterCommit()` in the owning Service — so a listener
 * publishing this can treat it as a committed fact, never a pending write.
 *
 * `expectedTime` is precomputed at dispatch time with a *fresh*
 * ExpectedTimeResolver instance (never the container's request-scoped one,
 * which memoises a session's ordering and would return a stale value for a
 * session just mutated in the same request) — see RealtimeNotifier.
 */
final class VisitChanged
{
    /**
     * @param  'booked'|'status_changed'|'cancelled'  $changeType
     * @param  array{type: 'patient'|'staff', id: int}  $actor
     */
    public function __construct(
        public readonly Visit $visit,
        public readonly string $changeType,
        public readonly array $actor,
        public readonly ?string $expectedTime,
    ) {}
}

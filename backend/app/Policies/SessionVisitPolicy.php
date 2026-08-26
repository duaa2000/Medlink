<?php

namespace App\Policies;

use App\Models\SessionVisit;
use App\Policies\Concerns\ScopesToClinic;
use Illuminate\Contracts\Auth\Authenticatable;

class SessionVisitPolicy
{
    use ScopesToClinic;

    public function view(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    public function viewQueue(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    /**
     * Scheduling Spec §7.6. Both staff roles may start the day: `doctor` and
     * `secretary` have identical privileges throughout, and authorization is by
     * clinic. Whether it is the *right moment* to start is a domain rule the
     * service enforces, not an authorization question.
     */
    public function start(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    public function pause(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    public function resume(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    /**
     * Manual session completion — denied to everyone, unconditionally.
     *
     * A session reaches `completed` only by derivation, once none of its
     * appointments is still waiting or active
     * (SessionLifecycleService::completeIfFinished). Letting a person assert it
     * would allow a day to be closed while a patient is still in the waiting
     * room — including a `deferred` patient, who is present and expecting to be
     * seen (Scheduling Spec §10).
     *
     * Kept present-and-denied rather than deleted so that adding a route later
     * cannot silently re-enable it.
     */
    public function complete(Authenticatable $user, SessionVisit $session): bool
    {
        return false;
    }

    public function cancelDay(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }

    /**
     * Postponement — moving patients to another date.
     *
     * Denied unconditionally, and present rather than omitted so the refusal is
     * explicit and testable. Postponement needs the delay-propagation rules
     * (Scheduling Spec §12) and the internal ordering key (§8.2), whose gap width
     * and rebalance trigger are still UNRESOLVED (§20 item 4). No route exposes
     * this today; the ability exists so that adding one cannot silently allow it.
     */
    public function adjust(Authenticatable $user, SessionVisit $session): bool
    {
        return false;
    }
}

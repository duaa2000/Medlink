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
     * Postponement — moving appointments later (STAFF_API_DOCS.md §7.7).
     *
     * An ordinary clinic-scope check since Spec v6 §11a approved the rule and
     * §7.7 contracted the endpoint. Both staff roles may postpone: `doctor` and
     * `secretary` have identical privileges throughout.
     *
     * Authorization covers the **source** session, which is the route's model.
     * A different-day postponement also touches a target session, and its
     * clinic is verified in the service — a policy that sees only the route
     * model cannot speak for a session named in the request body.
     */
    public function adjust(Authenticatable $user, SessionVisit $session): bool
    {
        return $this->staffBelongsToClinic($user, $session->clinic_id);
    }
}

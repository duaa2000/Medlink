<?php

namespace App\Policies\Concerns;

use App\Models\ClinicStaff;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Shared authorization rules for models that are reachable from BOTH the
 * Filament admin panel and the v1 API.
 *
 * Both members live here rather than being copied into each policy because they
 * are security boundaries: five policies making the same decision must make it
 * identically, and a divergent copy means either a broken admin panel or a
 * cross-tenant leak.
 */
trait ScopesToClinic
{
    /**
     * System admins keep unrestricted access; API principals fall through to the
     * per-ability rules.
     *
     * Clinic, Visit, and ClinicPatient are each edited through the Filament panel
     * *and* read through the API. Before these policies existed the panel had no
     * policy at all on those models and was therefore unrestricted, so denying
     * `User` here would silently revoke admin access to their own resources.
     *
     * This does not widen the API surface. Every v1 route is guarded by
     * `auth:patient` or `auth:staff`, whose Sanctum providers reject a `users`
     * token, and `sanctum.guard` is empty so an admin session cookie cannot
     * authenticate either — a `User` can never be the actor on an API request.
     * RoleScopedAuthTest holds that line.
     *
     * Every `users` row is a full system admin: the table has no role column and
     * User::canAccessPanel() returns true unconditionally. Narrowing that is a
     * product decision, not this trait's job.
     */
    public function before(?Authenticatable $user): ?bool
    {
        return $user instanceof User ? true : null;
    }

    /**
     * Active staff belonging to the given clinic.
     *
     * An inactive or soft-deleted staff record authorizes nothing, even while it
     * still holds a valid token.
     *
     * Roles are deliberately not consulted — `doctor` and `secretary` have
     * identical privileges. Authorization here is by clinic, not by role.
     */
    protected function staffBelongsToClinic(?Authenticatable $user, ?int $clinicId): bool
    {
        return $user instanceof ClinicStaff
            && $clinicId !== null
            && $user->clinic_id === $clinicId
            && $user->status === 'active'
            && $user->deleted_at === null;
    }
}

<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Filament admin-panel authorization for Doctor records.
 *
 * Every method previously read `Auth::check() && Auth::id() === $user->getAuthIdentifier()`,
 * which is always true — `$user` *is* the authenticated user, so it compared an
 * id with itself. The check looked like an ownership test but authorized every
 * caller. Replaced with the rule the panel actually relies on: the actor must be
 * a system admin (`users` table, `web` guard).
 *
 * `$user` is typed as Authenticatable, not User, so a clinic-staff or patient
 * principal returns false rather than raising a TypeError that would surface as
 * a 500.
 *
 * There is no admin role column: every `users` row is a full system admin, and
 * User::canAccessPanel() returns true unconditionally. Introducing roles is a
 * product decision and out of scope here.
 */
class DoctorPolicy
{
    /**
     * Only the API principals need excluding; admins fall through to the methods.
     */
    public function before(?Authenticatable $user): ?bool
    {
        return $user instanceof User ? null : false;
    }

    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof User;
    }

    public function view(Authenticatable $user): bool
    {
        return $user instanceof User;
    }

    public function create(Authenticatable $user): bool
    {
        return $user instanceof User;
    }

    public function update(Authenticatable $user): bool
    {
        return $user instanceof User;
    }

    public function delete(Authenticatable $user): bool
    {
        return $user instanceof User;
    }
}

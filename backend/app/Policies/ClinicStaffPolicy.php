<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Filament admin-panel authorization for ClinicStaff records.
 *
 * See DoctorPolicy for why the previous `Auth::id() === $user->getAuthIdentifier()`
 * body authorized everyone: it compared the authenticated user's id with its own.
 *
 * Creating clinic-staff logins is admin-only — there is no self-registration —
 * so this policy governs the one path that mints staff credentials.
 */
class ClinicStaffPolicy
{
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

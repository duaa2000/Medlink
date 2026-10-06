<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Filament admin-panel authorization for Specialization records.
 *
 * Specializations are reference data managed only by a System Admin, exactly
 * like doctors (see DoctorPolicy for why every `users` row is a full admin and
 * why `$user` is typed as Authenticatable). Registering the policy makes that
 * boundary explicit and reviewable in one place instead of leaving the model
 * without one — which would let any future principal through by default.
 */
class SpecializationPolicy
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

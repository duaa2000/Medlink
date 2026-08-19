<?php

namespace App\Policies;

use App\Models\ClinicStaff;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Auth;

class ClinicStaffPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function view(User $user, ClinicStaff $clinicStaff): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function create(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function update(User $user, ClinicStaff $clinicStaff): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function delete(User $user, ClinicStaff $clinicStaff): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }
}

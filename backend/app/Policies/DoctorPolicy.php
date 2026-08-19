<?php

namespace App\Policies;

use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Auth\Access\HandlesAuthorization;

class DoctorPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function view(User $user, Doctor $doctor): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function create(User $user): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function update(User $user, Doctor $doctor): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }

    public function delete(User $user, Doctor $doctor): bool
    {
        return Auth::check() && Auth::id() === $user->getAuthIdentifier();
    }
}

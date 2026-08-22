<?php

namespace App\Policies;

use App\Models\Clinic;
use App\Models\Patient;
use App\Policies\Concerns\ScopesToClinic;
use Illuminate\Contracts\Auth\Authenticatable;

class ClinicPolicy
{
    use ScopesToClinic;

    /**
     * A patient may look at any operating clinic; staff may look at their own.
     *
     * `status` here is the clinic's MedLink subscription state, so an inactive
     * clinic is invisible to patients entirely.
     */
    public function view(Authenticatable $user, Clinic $clinic): bool
    {
        if ($user instanceof Patient) {
            return $clinic->status === 'active' && $clinic->deleted_at === null;
        }

        return $this->staffBelongsToClinic($user, $clinic->id);
    }

    public function update(Authenticatable $user, Clinic $clinic): bool
    {
        return $this->staffBelongsToClinic($user, $clinic->id);
    }
}

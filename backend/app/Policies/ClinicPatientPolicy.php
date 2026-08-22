<?php

namespace App\Policies;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Policies\Concerns\ScopesToClinic;
use Illuminate\Contracts\Auth\Authenticatable;

class ClinicPatientPolicy
{
    use ScopesToClinic;

    public function viewAny(Authenticatable $user, Clinic $clinic): bool
    {
        return $this->staffBelongsToClinic($user, $clinic->id);
    }

    public function view(Authenticatable $user, ClinicPatient $clinicPatient): bool
    {
        return $this->staffBelongsToClinic($user, $clinicPatient->clinic_id);
    }
}

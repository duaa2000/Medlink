<?php

namespace App\Policies;

use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use App\Policies\Concerns\ScopesToClinic;
use Illuminate\Contracts\Auth\Authenticatable;

class ScheduleTemplatePolicy
{
    use ScopesToClinic;

    public function viewAny(Authenticatable $user, Clinic $clinic): bool
    {
        return $this->staffBelongsToClinic($user, $clinic->id);
    }

    public function create(Authenticatable $user, Clinic $clinic): bool
    {
        return $this->staffBelongsToClinic($user, $clinic->id);
    }

    public function view(Authenticatable $user, ScheduleTemplate $template): bool
    {
        return $this->staffBelongsToClinic($user, $template->clinic_id);
    }

    public function update(Authenticatable $user, ScheduleTemplate $template): bool
    {
        return $this->staffBelongsToClinic($user, $template->clinic_id);
    }

    public function delete(Authenticatable $user, ScheduleTemplate $template): bool
    {
        return $this->staffBelongsToClinic($user, $template->clinic_id);
    }
}

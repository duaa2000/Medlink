<?php

namespace App\Providers;

use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Policies\ClinicStaffPolicy;
use App\Policies\DoctorPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as BaseAuthServiceProvider;

class AuthServiceProvider extends BaseAuthServiceProvider
{
    protected $policies = [
        ClinicStaff::class => ClinicStaffPolicy::class,
        Doctor::class => DoctorPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();
    }
}

<?php

namespace App\Providers;

use App\Models\Clinic;
use App\Models\ClinicPatient;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\ScheduleTemplate;
use App\Models\SessionVisit;
use App\Models\Specialization;
use App\Models\Visit;
use App\Policies\ClinicPatientPolicy;
use App\Policies\ClinicPolicy;
use App\Policies\ClinicStaffPolicy;
use App\Policies\DoctorPolicy;
use App\Policies\ScheduleTemplatePolicy;
use App\Policies\SessionVisitPolicy;
use App\Policies\SpecializationPolicy;
use App\Policies\VisitPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as BaseAuthServiceProvider;

class AuthServiceProvider extends BaseAuthServiceProvider
{
    /**
     * Registered explicitly rather than by convention-based discovery, so the
     * full authorization surface is reviewable in one place.
     */
    protected $policies = [
        // Filament admin panel (web guard, users table).
        ClinicStaff::class => ClinicStaffPolicy::class,
        Doctor::class => DoctorPolicy::class,
        Specialization::class => SpecializationPolicy::class,

        // v1 API (patient / staff sanctum guards). Every one of these denies a
        // system admin in before(); admins act through Filament.
        Clinic::class => ClinicPolicy::class,
        ClinicPatient::class => ClinicPatientPolicy::class,
        ScheduleTemplate::class => ScheduleTemplatePolicy::class,
        SessionVisit::class => SessionVisitPolicy::class,
        Visit::class => VisitPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();
    }
}

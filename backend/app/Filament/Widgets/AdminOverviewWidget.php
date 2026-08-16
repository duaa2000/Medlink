<?php

namespace App\Filament\Widgets;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AdminOverviewWidget extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Total Doctors', Doctor::query()->count())
                ->description('Doctors in the system')
                ->descriptionIcon('heroicon-o-user-group', IconPosition::Before)
                ->color('primary'),
            Stat::make('Total Clinics', Clinic::query()->count())
                ->description('Active clinic records')
                ->descriptionIcon('heroicon-o-building-office-2', IconPosition::Before)
                ->color('success'),
            Stat::make('Clinic Staff Accounts', ClinicStaff::query()->count())
                ->description('Staff accounts on record')
                ->descriptionIcon('heroicon-o-users', IconPosition::Before)
                ->color('warning'),
            Stat::make('Registered Patients', Patient::query()->count())
                ->description('Verified and unverified patients')
                ->descriptionIcon('heroicon-o-user', IconPosition::Before)
                ->color('info'),
        ];
    }
}

<?php

namespace App\Filament\Resources\ClinicStaffResource\Pages;

use App\Filament\Resources\ClinicStaffResource;
use Filament\Resources\Pages\ViewRecord;

class ViewClinicStaff extends ViewRecord
{
    protected static string $resource = ClinicStaffResource::class;

    public function getTitle(): string
    {
        return 'Clinic Staff Details';
    }

    protected function getHeaderActions(): array
    {
        return [
            ClinicStaffResource::resetPasswordAction(),
        ];
    }
}

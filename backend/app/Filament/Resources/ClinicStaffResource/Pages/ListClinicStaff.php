<?php

namespace App\Filament\Resources\ClinicStaffResource\Pages;

use App\Filament\Resources\ClinicStaffResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListClinicStaff extends ListRecords
{
    protected static string $resource = ClinicStaffResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add Clinic Staff'),
        ];
    }
}

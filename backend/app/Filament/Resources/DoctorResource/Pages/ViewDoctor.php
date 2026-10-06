<?php

namespace App\Filament\Resources\DoctorResource\Pages;

use App\Filament\Resources\DoctorResource;
use Filament\Resources\Pages\ViewRecord;

class ViewDoctor extends ViewRecord
{
    protected static string $resource = DoctorResource::class;

    public function getTitle(): string
    {
        return 'Doctor Details';
    }

    protected function getHeaderActions(): array
    {
        return [
            DoctorResource::deleteAction(),
        ];
    }
}

<?php

namespace App\Filament\Resources\ClinicResource\Pages;

use App\Filament\Resources\ClinicResource;
use Filament\Resources\Pages\ViewRecord;

class ViewClinic extends ViewRecord
{
    protected static string $resource = ClinicResource::class;

    public function getTitle(): string
    {
        return 'Clinic Details';
    }
}

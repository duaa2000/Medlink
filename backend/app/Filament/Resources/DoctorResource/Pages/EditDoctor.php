<?php

namespace App\Filament\Resources\DoctorResource\Pages;

use App\Filament\Resources\DoctorResource;
use Filament\Resources\Pages\EditRecord;

class EditDoctor extends EditRecord
{
    protected static string $resource = DoctorResource::class;

    public function getTitle(): string
    {
        return 'Edit Doctor';
    }

    protected function getHeaderActions(): array
    {
        return [
            DoctorResource::deleteAction(),
        ];
    }
}

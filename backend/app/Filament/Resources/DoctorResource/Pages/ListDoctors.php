<?php

namespace App\Filament\Resources\DoctorResource\Pages;

use App\Filament\Resources\DoctorResource;
use App\Models\Doctor;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListDoctors extends ListRecords
{
    protected static string $resource = DoctorResource::class;

    protected function getTableQuery(): Builder
    {
        return Doctor::query()
            ->withCount(['clinics', 'clinicStaff'])
            ->with('specialization');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add Doctor'),
        ];
    }
}

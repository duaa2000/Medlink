<?php

namespace App\Filament\Resources\SpecializationResource\Pages;

use App\Filament\Resources\SpecializationResource;
use App\Models\Specialization;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListSpecializations extends ListRecords
{
    protected static string $resource = SpecializationResource::class;

    protected function getTableQuery(): Builder
    {
        return Specialization::query()->withCount('doctors');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add Specialization'),
        ];
    }
}

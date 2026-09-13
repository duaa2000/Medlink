<?php

namespace App\Filament\Resources\ScheduleTemplateResource\Pages;

use App\Filament\Resources\ScheduleTemplateResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewScheduleTemplate extends ViewRecord
{
    protected static string $resource = ScheduleTemplateResource::class;

    public function getTitle(): string
    {
        return 'Working Hours Details';
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}

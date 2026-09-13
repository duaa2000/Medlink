<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\ScheduleTemplateResource;
use App\Models\ScheduleTemplate;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The weekly working hours every clinic keeps, on the dashboard.
 *
 * Read-only on purpose: editing belongs on the Working Hours resource, where the
 * overlap check has the full form around it. Columns are the resource's own, so
 * the two views always describe a template the same way.
 */
class WeeklyWorkingHoursTableWidget extends TableWidget
{
    protected static ?string $heading = 'Weekly Working Hours';

    protected int | string | array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                ScheduleTemplate::query()
                    ->with('clinic.doctor')
                    ->tap(fn ($query) => ScheduleTemplateResource::sortByWeekOrder($query))
            )
            ->columns(ScheduleTemplateResource::scheduleColumns())
            ->recordUrl(fn (ScheduleTemplate $record): string => ScheduleTemplateResource::getUrl('view', ['record' => $record]))
            ->paginated([5, 10, 25]);
    }
}

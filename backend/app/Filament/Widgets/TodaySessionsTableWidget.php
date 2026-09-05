<?php

namespace App\Filament\Widgets;

use App\Filament\Support\StatusBadgeColor;
use App\Models\SessionVisit;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class TodaySessionsTableWidget extends TableWidget
{
    public function table(Table $table): Table
    {
        return $table
            ->query(
                SessionVisit::query()
                    ->with(['clinic.doctor'])
                    ->whereDate('session_date', today())
                    ->orderBy('session_date')
                    ->orderBy('start_time')
            )
            ->columns([
                TextColumn::make('clinic.doctor.full_name')
                    ->label('Doctor')
                    ->sortable(),
                TextColumn::make('clinic_id')
                    ->label('Clinic')
                    ->formatStateUsing(fn ($state) => $state ? 'Clinic #' . $state : '—')
                    ->sortable(),
                TextColumn::make('session_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),
                TextColumn::make('start_time')
                    ->label('Start')
                    ->sortable(),
                TextColumn::make('end_time')
                    ->label('End')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (?string $state): string => StatusBadgeColor::forSession($state))
                    ->sortable(),
            ])
            ->paginated([5]);
    }
}

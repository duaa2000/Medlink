<?php

namespace App\Filament\Widgets;

use App\Filament\Support\StatusBadgeColor;
use App\Models\Visit;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class RecentBookingsTableWidget extends TableWidget
{
    public function table(Table $table): Table
    {
        return $table
            ->query(
                Visit::query()
                    ->with(['clinic.doctor', 'sessionVisit'])
                    ->latest('booked_at')
                    ->limit(10)
            )
            ->columns([
                TextColumn::make('clinic.doctor.full_name')
                    ->label('Doctor')
                    ->sortable(),
                TextColumn::make('clinic_id')
                    ->label('Clinic')
                    ->formatStateUsing(fn ($state) => $state ? 'Clinic #' . $state : '—')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (?string $state): string => StatusBadgeColor::forVisit($state))
                    ->sortable(),
                TextColumn::make('booking_channel')
                    ->label('Channel')
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('booked_at')
                    ->label('Booked')
                    ->dateTime()
                    ->sortable(),
            ])
            ->paginated([5]);
    }
}

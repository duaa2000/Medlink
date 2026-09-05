<?php

namespace App\Filament\Widgets;

use App\Filament\Support\StatusBadgeColor;
use App\Models\Visit;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class NeedsAttentionWidget extends TableWidget
{
    public function table(Table $table): Table
    {
        $overCapacity = Visit::query()
            ->with(['clinic.doctor'])
            ->where('is_over_capacity', true)
            ->latest('booked_at')
            ->limit(10);

        return $table
            ->query($overCapacity)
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
                TextColumn::make('is_over_capacity')
                    ->label('Issue')
                    ->formatStateUsing(fn () => 'Over capacity')
                    ->badge()
                    ->color('danger')
                    ->sortable(),
            ])
            ->paginated([5]);
    }
}

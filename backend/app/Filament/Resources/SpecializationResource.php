<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\SpecializationResource\Pages;
use App\Models\Specialization;
use App\Models\User;
use App\Services\Deletion\DeletionImpact;
use App\Services\Deletion\SpecializationDeletionService;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class SpecializationResource extends Resource
{
    protected static ?string $model = Specialization::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedAcademicCap;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(120),
                Toggle::make('is_active')->default(true)->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->sortable()->searchable(),
                TextColumn::make('doctors_count')->label('Doctors')->sortable(),
                IconColumn::make('is_active')->boolean()->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('is_active')
                    ->options([
                        1 => 'Active',
                        0 => 'Inactive',
                    ]),
            ])
            ->actions([
                static::deleteAction(),
            ])
            ->defaultSort('name');
    }

    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('Its doctors are kept and simply have no specialization afterwards.')
            ->describesImpactUsing(fn (Specialization $record): DeletionImpact => app(SpecializationDeletionService::class)->impactOf($record))
            ->deletesUsing(fn (Specialization $record, DeletionMode $mode, User $actor) => app(SpecializationDeletionService::class)->delete($record, $mode, $actor));
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Specializations';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSpecializations::route('/'),
            'create' => Pages\CreateSpecialization::route('/create'),
            'edit' => Pages\EditSpecialization::route('/{record}/edit'),
        ];
    }
}

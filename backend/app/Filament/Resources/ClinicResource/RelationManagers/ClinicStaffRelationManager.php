<?php

namespace App\Filament\Resources\ClinicResource\RelationManagers;

use App\Filament\Resources\ClinicStaffResource;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class ClinicStaffRelationManager extends RelationManager
{
    protected static string $relationship = 'clinicStaff';

    /**
     * Rendered with the page rather than lazily, for the reason documented on
     * ScheduleTemplatesRelationManager: a repeated `x-intersect` resume of a
     * lazy relation manager reaches the component as an unhandled
     * `__lazyLoad` call. This relation manager shares the clinic page's tabs
     * and so shares the failure mode.
     */
    protected static bool $isLazy = false;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return 'Clinic Staff';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('full_name')
            ->columns([
                Tables\Columns\TextColumn::make('full_name')->label('Full name')->sortable()->searchable(),
                Tables\Columns\TextColumn::make('phone')->sortable()->searchable(),
                Tables\Columns\TextColumn::make('role')->sortable()->searchable(),
                Tables\Columns\TextColumn::make('status')->sortable()->searchable(),
            ])
            ->headerActions([
                // Same field set and the same ClinicStaffResource::applyClinicContext()
                // assignment as the standalone Create page — the owner record here
                // *is* the Clinic, so it's passed straight through, never trusted
                // from client input.
                CreateAction::make()
                    ->label('Add Clinic Staff')
                    ->model(ClinicStaff::class)
                    ->relationship(fn (): Relation => $this->getOwnerRecord()->clinicStaff())
                    ->mutateFormDataUsing(fn (array $data): array => ClinicStaffResource::applyClinicContext(
                        $data,
                        $this->getOwnerRecord(),
                    ))
                    ->form(ClinicStaffResource::staffFieldComponents()),
            ])
            ->actions([
                EditAction::make()
                    ->mutateFormDataUsing(function (array $data): array {
                        // Clinic reassignment is not an approved product rule —
                        // the relationship stays fixed after creation.
                        unset($data['clinic_id'], $data['doctor_id']);

                        return $data;
                    })
                    ->form(ClinicStaffResource::staffFieldComponents(passwordRequired: false)),
                DeleteAction::make(),
            ])
            ->defaultSort('id', 'desc');
    }
}

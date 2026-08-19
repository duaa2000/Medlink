<?php

namespace App\Filament\Resources\DoctorResource\RelationManagers;

use App\Filament\Resources\ClinicResource;
use App\Models\Clinic;
use Filament\Actions\CreateAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class ClinicsRelationManager extends RelationManager
{
    protected static string $relationship = 'clinics';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return 'Clinics';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('address_text')
            ->columns([
                Tables\Columns\TextColumn::make('address_text')->label('Address')->sortable()->searchable(),
                Tables\Columns\TextColumn::make('contact_phone')->label('Phone')->sortable()->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('timezone')->sortable()->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('status')->sortable()->searchable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add Clinic')
                    ->model(Clinic::class)
                    ->relationship(fn (): Relation => $this->getOwnerRecord()->clinics())
                    ->mutateFormDataUsing(function (array $data): array {
                        $data['doctor_id'] = $this->getOwnerRecord()->getKey();

                        return $data;
                    })
                    ->form([
                        TextInput::make('address_text')->label('Address')->maxLength(255)->nullable(),
                        TextInput::make('contact_phone')->label('Phone')->tel()->maxLength(20)->nullable(),
                        TextInput::make('timezone')->label('Timezone')->default('Asia/Damascus')->maxLength(64),
                        Select::make('status')->label('Status')->options([
                            'active' => 'Active',
                            'inactive' => 'Inactive',
                        ])->default('active')->required(),
                    ]),
            ])
            ->actions([
                // Links out to the full Clinic resource's own View page (not a
                // relation-manager-local view) — that page already carries the
                // ClinicStaffRelationManager, giving the "clinics and staff
                // per clinic" drill-down from the doctor context.
                ViewAction::make()
                    ->label('More Details')
                    ->url(fn (Clinic $record): string => ClinicResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('id', 'desc');
    }
}

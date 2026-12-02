<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\DoctorResource\Pages;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use App\Rules\SyrianMobileNumber;
use App\Services\Deletion\DeletionImpact;
use App\Services\Deletion\DoctorDeletionService;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DoctorResource extends Resource
{
    protected static ?string $model = Doctor::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedUserGroup;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('full_name')
                    ->required()
                    ->maxLength(150),
                TextInput::make('phone')
                    ->required()
                    ->tel()
                    ->maxLength(20)
                    ->rules([new SyrianMobileNumber()]),
                TextInput::make('email')
                    ->email()
                    ->nullable()
                    ->maxLength(150),
                Select::make('specialization_id')
                    ->label('Specialization')
                    ->relationship('specialization', 'name')
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->createOptionForm([
                        TextInput::make('name')->required()->maxLength(120),
                        Toggle::make('is_active')->default(true)->required(),
                    ])
                    ->createOptionUsing(fn (array $data): int => Specialization::query()->create($data)->getKey()),
                TextInput::make('photo_path')
                    ->label('Photo Path')
                    ->nullable()
                    ->maxLength(255),
                Select::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ])
                    ->default('active')
                    ->required(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('full_name'),
                TextEntry::make('phone'),
                TextEntry::make('email'),
                TextEntry::make('specialization.name')->label('Specialization'),
                TextEntry::make('status')->label('Status'),
                TextEntry::make('is_active')->label('Active')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('clinics_count')->label('Clinic Count'),
                TextEntry::make('clinic_staff_count')->label('Clinic Staff Count'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('full_name')->sortable()->searchable(),
                TextColumn::make('phone')->sortable()->searchable(),
                TextColumn::make('email')->sortable()->searchable()->toggleable(),
                TextColumn::make('specialization.name')->label('Specialization')->sortable()->searchable(),
                TextColumn::make('clinics_count')->label('Clinics')->sortable(),
                TextColumn::make('clinic_staff_count')->label('Clinic Staff')->sortable(),
                TextColumn::make('status')->sortable()->searchable(),
                IconColumn::make('is_active')->boolean()->sortable(),
            ])
            ->filters([
                SelectFilter::make('specialization_id')
                    ->relationship('specialization', 'name')
                    ->label('Specialization'),
                SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
            ])
            ->actions([
                ViewAction::make()->label('More Details'),
                EditAction::make(),
                static::deleteAction(),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * Shared by the list row and the doctor's own pages. A doctor's clinics are
     * deleted with the doctor (DoctorDeletionService), so the modal lists what
     * will go before the admin types the confirmation.
     */
    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('The doctor\'s clinics are deleted with the doctor, and everything that belongs to them. Patient accounts are kept; only their link to those clinics is removed.')
            ->describesImpactUsing(fn (Doctor $record): DeletionImpact => app(DoctorDeletionService::class)->impactOf($record))
            ->deletesUsing(fn (Doctor $record, DeletionMode $mode, User $actor) => app(DoctorDeletionService::class)->delete($record, $mode, $actor));
    }

    /**
     * Ensures clinics_count/clinic_staff_count are available on every page
     * that resolves a Doctor record through the default query — not just
     * ListDoctors' own override — so the "More Details" infolist doesn't
     * silently show blank counts on View/Edit.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount(['clinics', 'clinicStaff']);
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Doctors';
    }

    public static function getRelations(): array
    {
        return [
            DoctorResource\RelationManagers\ClinicsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDoctors::route('/'),
            'create' => Pages\CreateDoctor::route('/create'),
            'view' => Pages\ViewDoctor::route('/{record}'),
            'edit' => Pages\EditDoctor::route('/{record}/edit'),
        ];
    }
}

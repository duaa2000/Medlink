<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PatientResource\Pages;
use App\Models\Patient;
use App\Rules\SyrianMobileNumber;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;

class PatientResource extends Resource
{
    protected static ?string $model = Patient::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedUser;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('full_name')->required()->maxLength(255),
                TextInput::make('phone')->required()->tel()->maxLength(20)->rules([new SyrianMobileNumber()]),
                DatePicker::make('date_of_birth')->nullable(),
                Select::make('gender')
                    ->options([
                        'male' => 'Male',
                        'female' => 'Female',
                    ])
                    ->nullable(),
                Select::make('governorate_id')
                    ->relationship('governorate', 'name')
                    ->nullable(),
                // No editable "active" input here: `is_active` is a MySQL stored
                // generated column (IF(deleted_at IS NULL, 1, NULL)), not a real
                // status field, and `patients` has no separate status column.
                // Deactivating a patient record is a soft-delete, not a toggle.
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('full_name')->sortable()->searchable(),
                TextColumn::make('phone')->sortable()->searchable(),
                TextColumn::make('gender')->sortable()->searchable()->toggleable(),
                TextColumn::make('governorate.name')->label('Governorate')->sortable()->searchable()->toggleable(),
                TextColumn::make('date_of_birth')->date()->sortable()->toggleable(),
                IconColumn::make('is_active')->boolean()->sortable(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Patients';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPatients::route('/'),
            'create' => Pages\CreatePatient::route('/create'),
            'edit' => Pages\EditPatient::route('/{record}/edit'),
        ];
    }
}

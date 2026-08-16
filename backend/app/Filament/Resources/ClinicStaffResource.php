<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClinicStaffResource\Pages;
use App\Models\ClinicStaff;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;

class ClinicStaffResource extends Resource
{
    protected static ?string $model = ClinicStaff::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedUserCircle;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('clinic_id')
                    ->relationship('clinic', 'address_text')
                    ->required(),
                Select::make('doctor_id')
                    ->relationship('doctor', 'full_name')
                    ->required(),
                Select::make('role')
                    ->options([
                        'doctor' => 'Doctor',
                        'secretary' => 'Secretary',
                    ])
                    ->required(),
                TextInput::make('full_name')->required()->maxLength(150),
                TextInput::make('phone')->required()->tel()->maxLength(20),
                TextInput::make('password')->password()->required()->maxLength(255),
                Toggle::make('is_active')->default(true)->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('full_name')->sortable()->searchable(),
                TextColumn::make('role')->sortable()->searchable(),
                TextColumn::make('clinic.address_text')->label('Clinic')->sortable()->searchable()->toggleable(),
                TextColumn::make('doctor.full_name')->label('Doctor')->sortable()->searchable()->toggleable(),
                TextColumn::make('phone')->sortable()->searchable(),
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
        return 'Clinic Staff';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClinicStaff::route('/'),
            'create' => Pages\CreateClinicStaff::route('/create'),
            'edit' => Pages\EditClinicStaff::route('/{record}/edit'),
        ];
    }
}

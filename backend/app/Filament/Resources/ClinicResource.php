<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClinicResource\Pages;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Governorate;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Table;

class ClinicResource extends Resource
{
    protected static ?string $model = Clinic::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('doctor_id')
                    ->relationship('doctor', 'full_name')
                    ->required(),
                Select::make('governorate_id')
                    ->relationship('governorate', 'name')
                    ->nullable(),
                TextInput::make('address_text')->maxLength(255)->nullable(),
                TextInput::make('contact_phone')->tel()->maxLength(20)->nullable(),
                TextInput::make('timezone')->default('Asia/Damascus')->maxLength(64),
                TextInput::make('examination_fee')->numeric()->step('0.01')->nullable(),
                Textarea::make('patient_notes')->rows(4)->nullable(),
                Toggle::make('show_phone_to_patients')->default(true),
                Toggle::make('allow_patient_time_selection')->default(false),
                Toggle::make('daily_booking_enabled')->default(true),
                TextInput::make('standard_appointment_duration_minutes')->numeric()->default(15)->minValue(1),
                TextInput::make('advance_booking_window_days')->numeric()->default(7)->minValue(1),
                TextInput::make('daily_booking_opens_minutes_before')->numeric()->nullable(),
                TextInput::make('daily_booking_closes_minutes_before')->numeric()->nullable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('doctor.full_name')->label('Doctor')->sortable()->searchable(),
                TextColumn::make('address_text')->limit(40)->sortable()->searchable()->toggleable(),
                TextColumn::make('contact_phone')->sortable()->searchable()->toggleable(),
                TextColumn::make('timezone')->sortable()->toggleable(),
                TextColumn::make('examination_fee')->money('USD')->sortable()->toggleable(),
                IconColumn::make('daily_booking_enabled')->boolean()->sortable(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Clinics';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClinics::route('/'),
            'create' => Pages\CreateClinic::route('/create'),
            'edit' => Pages\EditClinic::route('/{record}/edit'),
        ];
    }
}

<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\ClinicResource\Pages;
use App\Filament\Resources\ClinicResource\RelationManagers;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\User;
use App\Services\Deletion\ClinicDeletionService;
use App\Services\Deletion\DeletionImpact;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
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
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('governorate_id')
                    ->relationship('governorate', 'name_ar')
                    ->searchable()
                    ->preload()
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
                TimePicker::make('daily_booking_opens_at')
                    ->label('Daily Window Opens At')
                    ->native()
                    ->seconds(false)
                    ->format('H:i')
                    ->nullable()
                    ->rule('date_format:H:i'),
                Select::make('daily_booking_opens_days_before')
                    ->label('Daily Window Opens')
                    ->options([
                        0 => 'Same day',
                        1 => 'The evening before',
                    ])
                    ->default(0)
                    ->required()
                    ->rule('in:0,1'),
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
                TextEntry::make('doctor.full_name')->label('Doctor'),
                TextEntry::make('governorate.name_ar')->label('Governorate'),
                TextEntry::make('address_text')->label('Address'),
                TextEntry::make('contact_phone')->label('Phone'),
                TextEntry::make('timezone'),
                TextEntry::make('examination_fee')->money('USD'),
                TextEntry::make('status'),
                TextEntry::make('patient_notes')->label('Patient Notes')->placeholder('—'),
                TextEntry::make('show_phone_to_patients')->label('Show Phone to Patients')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('allow_patient_time_selection')->label('Allow Patient Time Selection')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('daily_booking_enabled')->label('Daily Booking Enabled')->formatStateUsing(fn ($state) => $state ? 'Yes' : 'No'),
                TextEntry::make('standard_appointment_duration_minutes')->label('Appointment Duration (min)'),
                TextEntry::make('advance_booking_window_days')->label('Advance Booking Window (days)'),
                TextEntry::make('daily_booking_opens_at')->label('Daily Window Opens At')->placeholder('—')->time('H:i'),
                TextEntry::make('daily_booking_opens_days_before')
                    ->label('Daily Window Opens')
                    ->formatStateUsing(fn ($state) => $state == 1 ? 'The evening before' : 'Same day'),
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
            ->actions([
                ViewAction::make()->label('More Details'),
                EditAction::make(),
                static::deleteAction(),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * Shared by the list row and the clinic's own pages. Deleting a clinic deletes
     * everything that belongs to it (ClinicDeletionService), so the modal lists
     * what will go before the admin types the confirmation.
     */
    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('Everything that belongs to this clinic is deleted with it. Patient accounts are kept; only their link to this clinic is removed.')
            ->describesImpactUsing(fn (Clinic $record): DeletionImpact => app(ClinicDeletionService::class)->impactOf($record))
            ->deletesUsing(fn (Clinic $record, DeletionMode $mode, User $actor) => app(ClinicDeletionService::class)->delete($record, $mode, $actor));
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Clinics';
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ScheduleTemplatesRelationManager::class,
            RelationManagers\ClinicStaffRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClinics::route('/'),
            'create' => Pages\CreateClinic::route('/create'),
            'view' => Pages\ViewClinic::route('/{record}'),
            'edit' => Pages\EditClinic::route('/{record}/edit'),
        ];
    }
}

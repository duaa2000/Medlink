<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VisitResource\Pages;
use App\Filament\Support\StatusBadgeColor;
use App\Models\Visit;
use Filament\Forms\Components\DateTimePicker;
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

class VisitResource extends Resource
{
    protected static ?string $model = Visit::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedCalendarDays;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('clinic_id')->relationship('clinic', 'address_text')->required(),
                Select::make('session_visit_id')->relationship('sessionVisit', 'id')->required(),
                Select::make('clinic_patient_id')->relationship('clinicPatient', 'id')->required(),
                TextInput::make('queue_number')->numeric()->required(),
                Select::make('status')->options([
                    'booked' => 'Booked',
                    'called' => 'Called',
                    'in_progress' => 'In Progress',
                    'completed' => 'Completed',
                    'no_show' => 'No Show',
                    'cancelled' => 'Cancelled',
                    'deferred' => 'Deferred',
                ])->default('booked')->required(),
                DateTimePicker::make('booked_at')->nullable(),
                DateTimePicker::make('called_at')->nullable(),
                DateTimePicker::make('checked_in_at')->nullable(),
                DateTimePicker::make('started_at')->nullable(),
                DateTimePicker::make('ended_at')->nullable(),
                Select::make('booked_by_staff_id')->relationship('bookedByStaff', 'full_name')->nullable(),
                TextInput::make('attendee_name')->maxLength(255)->nullable(),
                Select::make('booking_channel')->options([
                    'advance' => 'Advance',
                    'daily' => 'Daily',
                ])->default('advance')->required(),
                Toggle::make('is_over_capacity')->default(false),
                Textarea::make('cancellation_reason')->rows(3)->nullable(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('clinic.address_text')->label('Clinic')->sortable()->searchable()->toggleable(),
                TextColumn::make('queue_number')->sortable()->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (?string $state): string => StatusBadgeColor::forVisit($state))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('booking_channel')->badge()->color('gray')->sortable()->searchable(),
                TextColumn::make('booked_at')->dateTime()->sortable()->toggleable(),
                TextColumn::make('attendee_name')->sortable()->searchable()->toggleable(),
                IconColumn::make('is_over_capacity')
                    ->boolean()
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Visits / Appointments';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVisits::route('/'),
            'create' => Pages\CreateVisit::route('/create'),
            'edit' => Pages\EditVisit::route('/{record}/edit'),
        ];
    }
}

<?php

namespace App\Filament\Resources\VisitResource\Pages;

use App\Filament\Resources\VisitResource;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;

class EditVisit extends EditRecord
{
    protected static string $resource = VisitResource::class;

    /**
     * queue_number, booking_channel, and is_over_capacity are immutable /
     * historical per the approved Booking Policy (queue_number is stable
     * once assigned; is_over_capacity is fixed at booking creation and
     * never changed afterward). They're shown disabled for context, not
     * omitted outright, but disabled() alone is a UI convenience a
     * tampered request could bypass — mutateFormDataBeforeSave() below is
     * the actual server-side guarantee.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('clinic_id')->relationship('clinic', 'address_text')->required(),
                Select::make('session_visit_id')->relationship('sessionVisit', 'id')->required(),
                Select::make('clinic_patient_id')->relationship('clinicPatient', 'id')->required(),
                TextInput::make('queue_number')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false),
                Select::make('status')->options([
                    'booked' => 'Booked',
                    'called' => 'Called',
                    'in_progress' => 'In Progress',
                    'completed' => 'Completed',
                    'no_show' => 'No Show',
                    'cancelled' => 'Cancelled',
                    'deferred' => 'Deferred',
                ])->required(),
                DateTimePicker::make('booked_at')->nullable(),
                DateTimePicker::make('called_at')->nullable(),
                DateTimePicker::make('checked_in_at')->nullable(),
                DateTimePicker::make('started_at')->nullable(),
                DateTimePicker::make('ended_at')->nullable(),
                Select::make('booked_by_staff_id')->relationship('bookedByStaff', 'full_name')->nullable(),
                TextInput::make('attendee_name')->maxLength(255)->nullable(),
                Select::make('booking_channel')
                    ->options([
                        'advance' => 'Advance',
                        'daily' => 'Daily',
                    ])
                    ->disabled()
                    ->dehydrated(false),
                Toggle::make('is_over_capacity')
                    ->disabled()
                    ->dehydrated(false),
                Textarea::make('cancellation_reason')->rows(3)->nullable(),
            ]);
    }

    /**
     * Belt-and-suspenders: even if a tampered request smuggled these keys
     * into the payload, they are stripped before the record is saved.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['queue_number'], $data['booking_channel'], $data['is_over_capacity']);

        return $data;
    }
}

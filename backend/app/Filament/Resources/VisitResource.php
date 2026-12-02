<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Enums\VisitDeletionScope;
use App\Filament\Actions\ConfirmedBulkDeleteAction;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\VisitResource\Pages;
use App\Filament\Support\StatusBadgeColor;
use App\Models\User;
use App\Models\Visit;
use App\Services\Deletion\DeletionImpact;
use App\Services\Deletion\VisitDeletionService;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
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
use Illuminate\Validation\Rule;

class VisitResource extends Resource
{
    private const SCOPE_FIELD = 'scope';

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
            ->actions([
                static::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    static::deleteBulkAction(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * One appointment. The admin's confirmation is the choice, so an appointment
     * of a live queue may be deleted too (Scheduling Spec §11b) — except the one
     * whose patient is in the room, which the service refuses.
     */
    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('The appointment is removed from the queue and from the patient\'s list. Nobody else is renumbered.')
            ->describesImpactUsing(fn (Visit $record): DeletionImpact => app(VisitDeletionService::class)->impactOf($record))
            ->deletesUsing(function (Visit $record, DeletionMode $mode, User $actor): void {
                app(VisitDeletionService::class)->delete($record, $mode, $actor);
            });
    }

    /**
     * A selection, with the scope chosen explicitly: finished sessions only, or
     * every selected appointment including those of a live queue. Whatever is
     * kept is reported with its reason.
     */
    public static function deleteBulkAction(): ConfirmedBulkDeleteAction
    {
        return ConfirmedBulkDeleteAction::make()
            ->modalDescription('Choose which of the selected appointments to delete.')
            ->withFields([
                Radio::make(self::SCOPE_FIELD)
                    ->label('Appointments to delete')
                    ->options([
                        VisitDeletionScope::FinishedSessionsOnly->value => VisitDeletionScope::FinishedSessionsOnly->label(),
                        VisitDeletionScope::All->value => VisitDeletionScope::All->label(),
                    ])
                    ->descriptions([
                        VisitDeletionScope::FinishedSessionsOnly->value => 'Only appointments of completed or cancelled sessions. The rest are kept.',
                        VisitDeletionScope::All->value => 'Also appointments of sessions that are still open. Patients behind them may be shown earlier times.',
                    ])
                    ->default(VisitDeletionScope::FinishedSessionsOnly->value)
                    ->required()
                    ->rule(Rule::enum(VisitDeletionScope::class)),
            ])
            ->selectionLimit(VisitDeletionService::MAX_BULK)
            ->describesImpactUsing(fn (array $keys): DeletionImpact => app(VisitDeletionService::class)->impactOfMany($keys))
            ->deletesUsing(fn (array $keys, DeletionMode $mode, User $actor, array $data): string => app(VisitDeletionService::class)
                ->deleteMany($keys, VisitDeletionScope::from($data[self::SCOPE_FIELD]), $mode, $actor)
                ->summary());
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

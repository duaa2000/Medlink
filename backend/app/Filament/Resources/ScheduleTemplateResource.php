<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\ScheduleTemplateResource\Pages;
use App\Models\ScheduleTemplate;
use App\Models\User;
use App\Services\Clinics\ScheduleTemplateService;
use App\Services\Deletion\DeletionImpact;
use App\Services\Deletion\ScheduleTemplateDeletionService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Weekly working hours as the system admin sees them.
 *
 * Every write goes through {@see ScheduleTemplateService}, the same service the
 * Staff API uses, so the transactional overlap check (Booking Policy 8) is
 * enforced once rather than re-implemented for the panel. The form below
 * validates shape only; it is a boundary, not the authority.
 */
class ScheduleTemplateResource extends Resource
{
    protected static ?string $model = ScheduleTemplate::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedClock;

    /**
     * The week as clinics read it, independent of the ENUM's declaration order.
     * Mirrors ScheduleTemplateController::WEEK_ORDER.
     *
     * @var array<string, string>
     */
    public const DAYS = [
        'sunday' => 'Sunday',
        'monday' => 'Monday',
        'tuesday' => 'Tuesday',
        'wednesday' => 'Wednesday',
        'thursday' => 'Thursday',
        'friday' => 'Friday',
        'saturday' => 'Saturday',
    ];

    /**
     * Shared by the standalone pages and by the clinic's relation manager so the
     * two entry points cannot drift apart.
     *
     * @return array<int, mixed>
     */
    public static function scheduleFieldComponents(bool $includeClinic = true): array
    {
        return array_values(array_filter([
            $includeClinic
                ? Select::make('clinic_id')
                    ->label('Clinic')
                    ->relationship('clinic', 'address_text')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => static::clinicLabel($record))
                    ->searchable()
                    ->preload()
                    ->required()
                    // Moving a template to another clinic is not an approved
                    // product rule, and the overlap check is per clinic.
                    ->disabledOn('edit')
                : null,

            Select::make('day_of_week')
                ->label('Day')
                ->options(self::DAYS)
                ->required(),

            // Filament's own picker rather than the browser's native time input:
            // the native control only accepts a digit-by-digit sequence, while
            // this one offers hour and minute lists to click and still takes a
            // typed `HH:MM`. Working hours land on a five-minute boundary in
            // practice, so the minute list is stepped to keep it short; a typed
            // value is not restricted to those steps.
            TimePicker::make('start_time')
                ->label('Start time')
                ->native(false)
                ->seconds(false)
                ->minutesStep(5)
                ->displayFormat('H:i')
                ->placeholder('09:00')
                ->required(),

            TimePicker::make('end_time')
                ->label('End time')
                ->native(false)
                ->seconds(false)
                ->minutesStep(5)
                ->displayFormat('H:i')
                ->placeholder('13:00')
                ->after('start_time')
                ->required(),

            // Mandatory: a template with no capacity produces a session with no
            // placement map (Scheduling Spec 6.3.2). Same bounds as
            // StoreScheduleTemplateRequest.
            TextInput::make('max_patients')
                ->label('Total capacity')
                ->helperText('Total appointment capacity for a session generated from this template.')
                ->numeric()
                ->default(60)
                ->minValue(1)
                ->maxValue(1000)
                ->required(),

            // Booking Policy 6: a ceiling on Advance bookings, never a reserved
            // block, and never above total capacity. Empty means no ceiling.
            TextInput::make('advance_booking_quota')
                ->label('Advance booking quota')
                ->helperText('Maximum advance bookings. Leave empty for no ceiling.')
                ->numeric()
                ->minValue(0)
                ->lte('max_patients')
                ->nullable(),
        ]));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(static::scheduleFieldComponents());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('clinic.doctor.full_name')->label('Doctor'),
                TextEntry::make('clinic.address_text')->label('Clinic')->placeholder('-'),
                TextEntry::make('day_of_week')
                    ->label('Day')
                    ->formatStateUsing(fn (?string $state): string => self::DAYS[$state] ?? '-'),
                TextEntry::make('start_time')
                    ->label('Start time')
                    ->formatStateUsing(fn (?string $state): string => static::formatTime($state)),
                TextEntry::make('end_time')
                    ->label('End time')
                    ->formatStateUsing(fn (?string $state): string => static::formatTime($state)),
                TextEntry::make('duration')
                    ->label('Planned duration')
                    ->state(fn (ScheduleTemplate $record): string => static::formatDuration($record)),
                TextEntry::make('max_patients')->label('Total capacity'),
                TextEntry::make('advance_booking_quota')
                    ->label('Advance booking quota')
                    ->placeholder('No ceiling'),
                TextEntry::make('clinic.standard_appointment_duration_minutes')
                    ->label('Consultation duration (min)'),
                TextEntry::make('sessions_generated')
                    ->label('Sessions generated')
                    ->state(fn (ScheduleTemplate $record): int => $record->sessionVisits()->count()),
                TextEntry::make('created_at')->dateTime(),
                TextEntry::make('updated_at')->dateTime(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns(static::scheduleColumns())
            ->filters([
                SelectFilter::make('clinic_id')
                    ->label('Clinic')
                    ->relationship('clinic', 'address_text')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => static::clinicLabel($record))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('day_of_week')->label('Day')->options(self::DAYS),
            ])
            ->defaultSort(fn (Builder $query): Builder => static::sortByWeekOrder($query));
    }

    /**
     * @return array<int, TextColumn>
     */
    public static function scheduleColumns(bool $includeClinic = true): array
    {
        return array_values(array_filter([
            $includeClinic
                ? TextColumn::make('clinic.doctor.full_name')->label('Doctor')->sortable()->searchable()
                : null,
            $includeClinic
                ? TextColumn::make('clinic.address_text')->label('Clinic')->limit(30)->sortable()->searchable()->toggleable()
                : null,

            TextColumn::make('day_of_week')
                ->label('Day')
                ->badge()
                ->color('gray')
                ->formatStateUsing(fn (?string $state): string => self::DAYS[$state] ?? '-')
                ->sortable(),

            TextColumn::make('start_time')
                ->label('Start')
                ->formatStateUsing(fn (?string $state): string => static::formatTime($state))
                ->sortable(),

            TextColumn::make('end_time')
                ->label('End')
                ->formatStateUsing(fn (?string $state): string => static::formatTime($state))
                ->sortable(),

            // Derived for display only. The planned end is not an operational
            // deadline, so this is how long the window is planned to be, never a
            // statement about how long the session will run.
            TextColumn::make('duration')
                ->label('Duration')
                ->state(fn (ScheduleTemplate $record): string => static::formatDuration($record)),

            TextColumn::make('max_patients')->label('Capacity')->sortable(),

            TextColumn::make('advance_booking_quota')
                ->label('Advance quota')
                ->placeholder('No ceiling')
                ->sortable(),

            TextColumn::make('session_visits_count')
                ->label('Sessions')
                ->counts('sessionVisits')
                ->toggleable(),
        ]));
    }

    /**
     * Sunday-first, then chronological. FIELD() takes a fixed literal list and
     * never request input.
     */
    public static function sortByWeekOrder(Builder $query): Builder
    {
        return $query
            ->orderByRaw("FIELD(day_of_week, 'sunday','monday','tuesday','wednesday','thursday','friday','saturday')")
            ->orderBy('start_time');
    }

    /**
     * Turns the service's validation failure into a panel notification and stops
     * the action, so an overlapping window is reported to the admin rather than
     * surfacing as an unhandled exception.
     */
    public static function haltWithValidationMessages(ValidationException $exception): never
    {
        Notification::make()
            ->danger()
            ->title('Could not save the working hours')
            ->body(implode(' ', array_merge(...array_values($exception->errors()))))
            ->send();

        throw new Halt;
    }

    public static function service(): ScheduleTemplateService
    {
        return app(ScheduleTemplateService::class);
    }

    /**
     * Shared by the clinic's working-hours tab and the entry's own edit page.
     * Sessions already generated from the entry keep their own snapshotted
     * capacity, so a booked or running day is never disturbed.
     */
    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('Sessions already generated from this entry keep their own capacity and are not affected.')
            ->describesImpactUsing(fn (ScheduleTemplate $record): DeletionImpact => app(ScheduleTemplateDeletionService::class)->impactOf($record))
            ->deletesUsing(fn (ScheduleTemplate $record, DeletionMode $mode, User $actor) => app(ScheduleTemplateDeletionService::class)->delete($record, $mode, $actor));
    }

    private static function clinicLabel(mixed $record): string
    {
        $label = trim(implode(' - ', array_filter([
            $record->doctor?->full_name,
            $record->address_text,
        ])));

        return $label !== '' ? $label : 'Clinic #'.$record->getKey();
    }

    private static function formatTime(?string $value): string
    {
        return $value ? substr($value, 0, 5) : '-';
    }

    private static function formatDuration(ScheduleTemplate $record): string
    {
        if (! $record->start_time || ! $record->end_time) {
            return '-';
        }

        $minutes = (int) round(
            (strtotime((string) $record->end_time) - strtotime((string) $record->start_time)) / 60
        );

        if ($minutes <= 0) {
            return '-';
        }

        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('clinic.doctor');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Management';
    }

    public static function getNavigationLabel(): string
    {
        return 'Working Hours';
    }

    public static function getModelLabel(): string
    {
        return 'working hours';
    }

    public static function getPluralModelLabel(): string
    {
        return 'working hours';
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListScheduleTemplates::route('/'),
            'create' => Pages\CreateScheduleTemplate::route('/create'),
            'view' => Pages\ViewScheduleTemplate::route('/{record}'),
            'edit' => Pages\EditScheduleTemplate::route('/{record}/edit'),
        ];
    }
}

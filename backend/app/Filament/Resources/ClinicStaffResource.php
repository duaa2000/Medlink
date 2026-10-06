<?php

namespace App\Filament\Resources;

use App\Enums\DeletionMode;
use App\Filament\Actions\ConfirmedDeleteAction;
use App\Filament\Resources\ClinicStaffResource\Pages;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\User;
use App\Rules\SyrianMobileNumber;
use App\Services\Deletion\ClinicStaffDeletionService;
use App\Services\Deletion\DeletionImpact;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ClinicStaffResource extends Resource
{
    protected static ?string $model = ClinicStaff::class;

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedUserCircle;

    /**
     * The fields common to every Clinic Staff form, regardless of how the
     * clinic context is supplied (relation manager vs. standalone create).
     *
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    public static function staffFieldComponents(bool $passwordRequired = true): array
    {
        return [
            Select::make('role')
                ->options([
                    'doctor' => 'Doctor',
                    'secretary' => 'Secretary',
                ])
                ->required(),
            TextInput::make('full_name')->required()->maxLength(150),
            TextInput::make('phone')->required()->tel()->maxLength(20)->rules([new SyrianMobileNumber()]),
            TextInput::make('password')
                ->password()
                ->required($passwordRequired)
                ->confirmed()
                ->maxLength(255)
                ->helperText($passwordRequired ? null : 'Leave blank to keep the current password.'),
            TextInput::make('password_confirmation')
                ->password()
                ->label('Confirm Password')
                ->required($passwordRequired)
                ->maxLength(255),
            Select::make('status')
                ->options([
                    'active' => 'Active',
                    'inactive' => 'Inactive',
                ])
                ->default('active')
                ->required(),
        ];
    }

    /**
     * A staff account's password can never be displayed (it is stored
     * hashed and is not reversible — see the model's `'password' =>
     * 'hashed'` cast), so the only server-side remedy for a lost or
     * compromised password is setting a new one. Shared by the View page
     * header action so the modal's fields and write path have one
     * definition.
     */
    public static function resetPasswordAction(): Action
    {
        return Action::make('resetPassword')
            ->label('Reset Password')
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->authorize('update')
            ->modalHeading('Reset Password')
            ->modalSubmitActionLabel('Reset Password')
            ->form([
                TextInput::make('password')
                    ->label('New Password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->confirmed()
                    ->maxLength(255),
                TextInput::make('password_confirmation')
                    ->label('Confirm New Password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (ClinicStaff $record, array $data): void {
                // The 'hashed' cast on ClinicStaff::password hashes this on
                // assignment, the same as every other write path.
                $record->update(['password' => $data['password']]);

                Notification::make()
                    ->title('Password reset')
                    ->success()
                    ->send();
            });
    }

    /**
     * Shared by every place a staff account can be deleted from, so the
     * confirmation and the deletion service are defined once.
     */
    public static function deleteAction(): ConfirmedDeleteAction
    {
        return ConfirmedDeleteAction::make()
            ->modalDescription('The account can no longer sign in, and its signed-in devices are signed out. Appointments this member booked are kept.')
            ->describesImpactUsing(fn (ClinicStaff $record): DeletionImpact => app(ClinicStaffDeletionService::class)->impactOf($record))
            ->deletesUsing(fn (ClinicStaff $record, DeletionMode $mode, User $actor) => app(ClinicStaffDeletionService::class)->delete($record, $mode, $actor));
    }

    /**
     * A searchable clinic picker for the standalone create form, labelled
     * with real fields only (clinic address + doctor name — Clinic has no
     * dedicated "name" column).
     */
    public static function clinicSelectComponent(): Select
    {
        return Select::make('clinic_id')
            ->label('Clinic')
            ->relationship(
                name: 'clinic',
                titleAttribute: 'address_text',
                modifyQueryUsing: fn ($query) => $query->with('doctor'),
            )
            ->getOptionLabelFromRecordUsing(
                fn (Clinic $record) => ($record->address_text ?: 'Clinic #' . $record->id)
                    . ' — Dr. ' . ($record->doctor?->full_name ?? 'Unassigned')
            )
            ->searchable(['address_text'])
            ->preload()
            ->required();
    }

    /**
     * Server-side clinic/doctor assignment shared by the standalone Create
     * page and the ClinicStaffRelationManager, so the two creation paths
     * cannot drift. $clinic is always resolved from a real, freshly-fetched
     * record — never trusted directly from client input.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyClinicContext(array $data, Clinic $clinic): array
    {
        $data['clinic_id'] = $clinic->id;
        $data['doctor_id'] = $clinic->doctor_id;

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(static::staffFieldComponents());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('full_name'),
                TextEntry::make('phone'),
                TextEntry::make('role'),
                TextEntry::make('status'),
                TextEntry::make('clinic.address_text')->label('Clinic'),
                TextEntry::make('doctor.full_name')->label('Doctor'),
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
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray')
                    ->sortable()
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'active' => 'Active',
                        'inactive' => 'Inactive',
                    ]),
            ])
            ->actions([
                ViewAction::make()->label('More Details'),
                EditAction::make(),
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
            'view' => Pages\ViewClinicStaff::route('/{record}'),
            'edit' => Pages\EditClinicStaff::route('/{record}/edit'),
        ];
    }
}

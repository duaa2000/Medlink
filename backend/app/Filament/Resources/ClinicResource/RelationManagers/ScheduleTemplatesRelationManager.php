<?php

namespace App\Filament\Resources\ClinicResource\RelationManagers;

use App\Filament\Resources\ScheduleTemplateResource;
use App\Models\Clinic;
use App\Models\ScheduleTemplate;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * A clinic's weekly working hours, shown on its own page.
 *
 * Columns and form fields come from ScheduleTemplateResource so this view and
 * the standalone Working Hours resource cannot drift, and every write goes
 * through ScheduleTemplateService for the transactional overlap check.
 */
class ScheduleTemplatesRelationManager extends RelationManager
{
    protected static string $relationship = 'scheduleTemplates';

    /**
     * Rendered with the page instead of on scroll.
     *
     * Livewire injects the lazy placeholder's resume call as `x-intersect`, not
     * `x-intersect.once`, and its lazy hook stops handling `__lazyLoad` once the
     * component reports `lazyLoaded: true`. A second intersection — easy to
     * cause on this page, where the relation managers are tabs that hide and
     * reveal the placeholder — therefore reaches the component itself and fails
     * with `Public method [__lazyLoad] not found`. A clinic has a handful of
     * templates, so rendering eagerly costs nothing measurable and removes the
     * failure mode rather than narrowing the window in which it happens.
     */
    protected static bool $isLazy = false;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return 'Working Hours';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('day_of_week')
            // The clinic is the owner record, so its columns would be noise.
            ->columns(ScheduleTemplateResource::scheduleColumns(includeClinic: false))
            ->headerActions([
                CreateAction::make()
                    ->label('Add Working Hours')
                    ->form(ScheduleTemplateResource::scheduleFieldComponents(includeClinic: false))
                    ->using(function (array $data): ScheduleTemplate {
                        try {
                            return ScheduleTemplateResource::service()->create($this->clinic(), $data);
                        } catch (ValidationException $exception) {
                            ScheduleTemplateResource::haltWithValidationMessages($exception);
                        }
                    }),
            ])
            ->actions([
                EditAction::make()
                    ->form(ScheduleTemplateResource::scheduleFieldComponents(includeClinic: false))
                    ->using(function (ScheduleTemplate $record, array $data): ScheduleTemplate {
                        try {
                            return ScheduleTemplateResource::service()->update($record, $data)->template;
                        } catch (ValidationException $exception) {
                            ScheduleTemplateResource::haltWithValidationMessages($exception);
                        }
                    }),
                // Soft delete. Sessions already generated from this template keep
                // their own snapshotted capacity, so a booked or running day is
                // never disturbed.
                DeleteAction::make(),
            ])
            ->defaultSort(fn (Builder $query): Builder => ScheduleTemplateResource::sortByWeekOrder($query));
    }

    private function clinic(): Clinic
    {
        /** @var Clinic $clinic */
        $clinic = $this->getOwnerRecord();

        return $clinic;
    }
}

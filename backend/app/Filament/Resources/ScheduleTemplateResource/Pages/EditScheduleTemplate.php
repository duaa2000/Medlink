<?php

namespace App\Filament\Resources\ScheduleTemplateResource\Pages;

use App\Filament\Resources\ScheduleTemplateResource;
use App\Models\ScheduleTemplate;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditScheduleTemplate extends EditRecord
{
    protected static string $resource = ScheduleTemplateResource::class;

    public function getTitle(): string
    {
        return 'Edit Working Hours';
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            ScheduleTemplateResource::deleteAction(),
        ];
    }

    /**
     * Moving a template between clinics is not an approved product rule, and the
     * overlap check is per clinic, so the field is dropped rather than applied.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ScheduleTemplate $record */
        unset($data['clinic_id']);

        try {
            return ScheduleTemplateResource::service()->update($record, $data)->template;
        } catch (ValidationException $exception) {
            ScheduleTemplateResource::haltWithValidationMessages($exception);
        }
    }
}

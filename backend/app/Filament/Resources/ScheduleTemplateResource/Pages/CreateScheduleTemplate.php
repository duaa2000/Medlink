<?php

namespace App\Filament\Resources\ScheduleTemplateResource\Pages;

use App\Filament\Resources\ScheduleTemplateResource;
use App\Models\Clinic;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateScheduleTemplate extends CreateRecord
{
    protected static string $resource = ScheduleTemplateResource::class;

    public function getTitle(): string
    {
        return 'Add Working Hours';
    }

    /**
     * Delegates to the shared service instead of writing the model directly, so
     * the panel gets the same transactional overlap check as the Staff API. The
     * clinic is resolved to a model here because the service owns assigning
     * `clinic_id`; it is never taken from the submitted array.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $clinic = Clinic::query()->findOrFail($data['clinic_id']);
        unset($data['clinic_id']);

        try {
            return ScheduleTemplateResource::service()->create($clinic, $data);
        } catch (ValidationException $exception) {
            ScheduleTemplateResource::haltWithValidationMessages($exception);
        }
    }
}

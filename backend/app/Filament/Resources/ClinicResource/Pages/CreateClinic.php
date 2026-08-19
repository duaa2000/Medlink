<?php

namespace App\Filament\Resources\ClinicResource\Pages;

use App\Filament\Resources\ClinicResource;
use App\Models\Doctor;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateClinic extends CreateRecord
{
    protected static string $resource = ClinicResource::class;

    /**
     * doctor_id arrives from a Select bound to a real relationship, but it
     * is still client-submitted input — re-fetch the record server-side
     * rather than trusting the id, matching the same pattern already used
     * for Clinic Staff's clinic selection.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $doctor = Doctor::query()->find($data['doctor_id'] ?? null);

        if (! $doctor) {
            throw ValidationException::withMessages([
                'doctor_id' => 'Select a valid, existing doctor.',
            ]);
        }

        $data['doctor_id'] = $doctor->id;

        return $data;
    }
}

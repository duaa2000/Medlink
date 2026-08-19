<?php

namespace App\Filament\Resources\ClinicStaffResource\Pages;

use App\Filament\Resources\ClinicStaffResource;
use App\Models\Clinic;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

class CreateClinicStaff extends CreateRecord
{
    protected static string $resource = ClinicStaffResource::class;

    /**
     * The standalone create page needs a clinic picker that the relation-manager
     * path doesn't (the owning clinic is implicit there). Everything else is the
     * shared field set from the Resource.
     */
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            ClinicStaffResource::clinicSelectComponent(),
            ...ClinicStaffResource::staffFieldComponents(),
        ]);
    }

    /**
     * clinic_id arrives from a Select bound to a real relationship, but it is
     * still client-submitted input — re-fetch the record server-side rather
     * than trusting the id, and derive doctor_id from it. doctor_id is never
     * exposed as an editable input on this form.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $clinic = Clinic::query()->find($data['clinic_id'] ?? null);

        if (! $clinic) {
            throw ValidationException::withMessages([
                'clinic_id' => 'Select a valid, existing clinic.',
            ]);
        }

        return ClinicStaffResource::applyClinicContext($data, $clinic);
    }
}

<?php

namespace App\Filament\Resources\ClinicStaffResource\Pages;

use App\Filament\Resources\ClinicStaffResource;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;

class EditClinicStaff extends EditRecord
{
    protected static string $resource = ClinicStaffResource::class;

    /**
     * No clinic picker here — the clinic relationship is fixed after
     * creation (see mutateFormDataBeforeSave). Password is optional on
     * edit, unlike create, so admins aren't forced to set a new one just
     * to change role/status.
     */
    public function form(Schema $schema): Schema
    {
        return $schema->components(ClinicStaffResource::staffFieldComponents(passwordRequired: false));
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (empty($data['password'])) {
            unset($data['password']);
        }

        // Clinic reassignment is not an approved product rule — the
        // relationship is fixed at creation. See ClinicStaffRelationManager
        // for the same rule enforced on that edit path.
        unset($data['clinic_id'], $data['doctor_id']);

        return $data;
    }
}

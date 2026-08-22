<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ClinicStaff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The authenticated staff member, with the clinic context their client needs.
 *
 * `role` is returned for display only — doctor and secretary have identical
 * privileges, and authorization is by clinic.
 *
 * @mixin ClinicStaff
 */
class StaffProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'role' => $this->role,
            'status' => $this->status,
            'clinic' => $this->relationLoaded('clinic') && $this->clinic ? [
                'clinic_id' => $this->clinic->id,
                'address_text' => $this->clinic->address_text,
                'timezone' => $this->clinic->timezone,
            ] : null,
            'doctor' => $this->relationLoaded('doctor') && $this->doctor ? [
                'id' => $this->doctor->id,
                'full_name' => $this->doctor->full_name,
            ] : null,
        ];
    }
}

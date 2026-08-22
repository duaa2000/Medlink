<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A patient as shown to clinic staff.
 *
 * The phone is included because staff need to call patients; the clinic's
 * show_phone_to_patients setting governs the *clinic's* number on the public
 * profile and does not apply here.
 *
 * @mixin Patient
 */
class PatientSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'gender' => $this->gender,
            'date_of_birth' => $this->date_of_birth?->toDateString(),
        ];
    }
}

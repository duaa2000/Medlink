<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ClinicPatient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A patient's record at one clinic.
 *
 * `no_show_score` is deliberately absent. The column exists but is reserved for
 * future development and entirely unused: no rule reads it, nothing writes it,
 * and the Scheduling Algorithm specification (§19) forbids it appearing in any
 * API response. An earlier draft of the staff documentation published it in
 * error; that has been corrected.
 *
 * @mixin ClinicPatient
 */
class ClinicPatientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'patient' => $this->relationLoaded('patient') && $this->patient
                ? new PatientSummaryResource($this->patient)
                : null,
            'status' => $this->status,
            'first_visit_at' => $this->first_visit_at?->toIso8601String(),
            'visits_count' => $this->whenCounted('visits'),
        ];
    }
}

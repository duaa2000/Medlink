<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Doctor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The consolidated public doctor profile: the doctor plus every clinic they
 * practise at, with public-only detail.
 *
 * This is the single entry point for public browsing — it replaced the separate
 * clinic index and clinic-detail endpoints, which no longer exist.
 *
 * @mixin Doctor
 */
class DoctorProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'photo_url' => $this->photo_path ? asset('storage/'.$this->photo_path) : null,
            'specialization' => $this->relationLoaded('specialization') && $this->specialization
                ? new SpecializationResource($this->specialization)
                : null,
            'clinics' => PublicClinicResource::collection(
                $this->relationLoaded('clinics') ? $this->clinics : collect()
            ),
        ];
    }
}

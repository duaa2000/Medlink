<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Doctor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A doctor in the discovery list.
 *
 * Never exposes phone, email, or status — those are administrative fields.
 *
 * @mixin Doctor
 */
class DoctorListResource extends JsonResource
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
            'clinic_count' => $this->relationLoaded('clinics') ? $this->clinics->count() : null,
            'governorates' => $this->relationLoaded('clinics')
                ? $this->clinics
                    ->pluck('governorate')
                    ->filter()
                    ->unique('id')
                    ->values()
                    ->map(fn ($governorate) => new GovernorateResource($governorate))
                    ->all()
                : [],
            // Distance to the doctor's nearest clinic. Null unless the caller
            // supplied coordinates; set by the directory service, not queried here.
            // Geolocation is not used by the current client, so this is normally
            // null — retained because the search path is built and tested.
            'nearest_distance_km' => $this->nearest_distance_km !== null
                ? round((float) $this->nearest_distance_km, 1)
                : null,

            // The full public detail of every active clinic, so the patient can
            // choose where to book without a second request — the mobile app has
            // no doctor-detail screen.
            //
            // Not narrowed by a governorate filter: that filter selects doctors,
            // and a doctor always serialises identically here and on the profile
            // endpoint. Same resource class as the profile, so the two shapes
            // cannot drift apart.
            'clinics' => PublicClinicResource::collection(
                $this->relationLoaded('clinics') ? $this->clinics : collect()
            ),
        ];
    }
}

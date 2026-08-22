<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The authenticated patient's own profile.
 *
 * phone_verified_at is never emitted; a derived boolean is exposed instead.
 *
 * @mixin Patient
 */
class PatientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'full_name' => $this->full_name,
            'date_of_birth' => $this->date_of_birth?->toDateString(),
            'gender' => $this->gender,
            'governorate' => $this->relationLoaded('governorate') && $this->governorate
                ? new GovernorateResource($this->governorate)
                : null,
            'is_phone_verified' => $this->phone_verified_at !== null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

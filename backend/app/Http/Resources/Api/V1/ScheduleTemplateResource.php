<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ScheduleTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ScheduleTemplate */
class ScheduleTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'day_of_week' => $this->day_of_week,
            'start_time' => $this->start_time ? substr($this->start_time, 0, 5) : null,
            'end_time' => $this->end_time ? substr($this->end_time, 0, 5) : null,
            'max_patients' => $this->max_patients,
            'advance_booking_quota' => $this->advance_booking_quota,
        ];
    }
}

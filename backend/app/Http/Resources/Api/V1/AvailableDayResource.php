<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One bookable day in the availability window.
 *
 * Capacity information only. There are deliberately no per-patient slot times,
 * no positions, no queue numbers and no expected times: those are established
 * when a booking is created (Scheduling Spec §4), which is not implemented yet.
 *
 * The resource wraps a plain array built by AvailabilityWindowService.
 */
class AvailableDayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'date' => $this->resource['date'],
            'day_of_week' => $this->resource['day_of_week'],
            'sessions' => $this->resource['sessions'],
        ];
    }
}

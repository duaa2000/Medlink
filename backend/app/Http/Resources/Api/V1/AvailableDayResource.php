<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One bookable day in the availability window.
 *
 * Capacity information only. There are deliberately no per-patient slot times,
 * no positions, no queue numbers and no expected times: those come from the
 * distribution and queue run, which are not implemented.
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

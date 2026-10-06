<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Scheduling\AvailableSlot;
use App\Services\Scheduling\AvailableSlots;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The available-slots list as staff clients receive it.
 *
 * Exactly a key and a time per entry — no label, reason, queue number or
 * patient data. The list carries no explanation by design (Spec v12).
 *
 * @mixin AvailableSlots
 */
class AvailableSlotsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'session_id' => $this->sessionId,
            'generated_at' => $this->generatedAt->toIso8601String(),
            'default_slot_key' => $this->defaultSlotKey(),
            'slots' => array_map(
                static fn (AvailableSlot $slot): array => [
                    'slot_key' => $slot->slotKey,
                    'time' => $slot->time->toIso8601String(),
                ],
                $this->slots,
            ),
        ];
    }
}

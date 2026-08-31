<?php

namespace App\Models;

use App\Enums\DevicePlatform;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One FCM registration token belonging to one Patient or ClinicStaff member
 * (NOTIFICATION_SYSTEM_PLAN.md §3.5).
 *
 * A row is a device, not a person: the same owner may hold several (phone,
 * tablet, browser), and a token that reappears under a different owner is
 * reassigned rather than duplicated — see DeviceTokenService::register().
 */
#[Fillable(['owner_type', 'owner_id', 'token', 'platform', 'last_seen_at'])]
class DeviceToken extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'platform' => DevicePlatform::class,
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Resolves through the morph map registered in AppServiceProvider, so
     * `owner_type` holds `patient` / `clinic_staff` rather than a class name.
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}

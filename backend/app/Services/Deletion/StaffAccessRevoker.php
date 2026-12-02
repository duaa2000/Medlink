<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\RefreshToken;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Ends every way a clinic-staff member can still reach the system.
 *
 * Trashing the staff row already stops a login and Sanctum's lookup, but the
 * token rows would otherwise outlive the account, and a device token would keep
 * FCM addressing a person who no longer exists.
 *
 * This is the one place that knows the same owner is stored under two spellings:
 * Sanctum's `personal_access_tokens` and `device_tokens` use the morph alias
 * (`clinic_staff`, from the morph map), while `refresh_tokens` — written by
 * ApiTokenService — stores the class name. Revoking by one spelling only would
 * leave the other behind, so each table is matched on both.
 */
class StaffAccessRevoker
{
    /**
     * @param  list<int>  $staffIds
     */
    public function revokeAllFor(array $staffIds, DeletionMode $mode): void
    {
        if ($staffIds === []) {
            return;
        }

        $owners = [(new ClinicStaff)->getMorphClass(), ClinicStaff::class];

        $refreshTokens = RefreshToken::query()
            ->whereIn('tokenable_type', $owners)
            ->whereIn('tokenable_id', $staffIds);

        if ($mode->isPermanent()) {
            $refreshTokens->delete();
        } else {
            // Kept as a revoked record rather than deleted: it says the session
            // ended, which is all a recoverable deletion needs to preserve.
            $refreshTokens->whereNull('revoked_at')->update(['revoked_at' => Carbon::now()]);
        }

        PersonalAccessToken::query()
            ->whereIn('tokenable_type', $owners)
            ->whereIn('tokenable_id', $staffIds)
            ->delete();

        DeviceToken::query()
            ->whereIn('owner_type', $owners)
            ->whereIn('owner_id', $staffIds)
            ->delete();
    }
}

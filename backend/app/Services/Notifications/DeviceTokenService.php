<?php

namespace App\Services\Notifications;

use App\Enums\DevicePlatform;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\Patient;
use Illuminate\Support\Facades\DB;

/**
 * Registers and retires the FCM device tokens push notifications are sent to
 * (NOTIFICATION_SYSTEM_PLAN.md §3.5).
 *
 * The authoritative home for what registration means, so both the patient and
 * the staff endpoint get identical behaviour from one implementation.
 */
class DeviceTokenService
{
    /**
     * Records that $owner is currently reachable on $token.
     *
     * Idempotent by construction: the endpoint is safe to retry, and a client
     * that re-registers on every launch (as §5.1 tells it to) produces one row,
     * not one per launch.
     *
     * A token already registered to somebody else is *reassigned*, not
     * rejected. The token identifies a device installation, so the same value
     * reappearing under a new owner means the device changed hands or the app
     * was reinstalled for a different account — and continuing to treat the
     * previous owner as reachable there would send one person's notifications
     * to another person's phone.
     */
    public function register(Patient|ClinicStaff $owner, string $token, DevicePlatform $platform): DeviceToken
    {
        // updateOrCreate keyed on the unique column, inside a transaction: two
        // concurrent registrations of the same token cannot both insert, and
        // the loser of that race updates rather than failing the request.
        return DB::transaction(fn (): DeviceToken => DeviceToken::updateOrCreate(
            ['token' => $token],
            [
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'platform' => $platform,
                'last_seen_at' => now(),
            ],
        ));
    }

    /**
     * Drops a token FCM has told us is dead (§3.7, §5.3).
     *
     * Deleted rather than flagged: an unregistered token can never become valid
     * again, and keeping it would only mean attempting the same failed send on
     * every subsequent notification.
     */
    public function forget(string $token): void
    {
        DeviceToken::query()->where('token', $token)->delete();
    }

    /**
     * The tokens a notification to $owner should be delivered to.
     *
     * @return list<string>
     */
    public function activeTokensFor(Patient|ClinicStaff $owner): array
    {
        return $owner->deviceTokens()
            ->orderByDesc('last_seen_at')
            ->pluck('token')
            ->all();
    }
}

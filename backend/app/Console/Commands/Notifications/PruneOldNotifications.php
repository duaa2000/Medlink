<?php

namespace App\Console\Commands\Notifications;

use App\Models\DeviceToken;
use App\Models\Notification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * NOTIFICATION_SYSTEM_PLAN.md §3.7 — the retention policy for the two tables
 * this feature owns.
 *
 * Notification rows are **soft**-deleted: they are the record of what a patient
 * or a staff member was told, so "why did I never hear about this" stays
 * answerable after the row leaves ordinary queries. Device tokens are **hard**-
 * deleted, because a stale device identifier has no audit or medical value and
 * keeping it only invites sending to it again.
 *
 * Touches nothing else. No visit, session, patient or staff record is read or
 * written, and no notification is dispatched.
 */
class PruneOldNotifications extends Command
{
    /**
     * Deleted in batches so a first run against a long backlog does not hold one
     * enormous write open. Each batch is an independent statement; interrupting
     * the command mid-run simply leaves the remainder for tomorrow.
     */
    private const BATCH_SIZE = 1000;

    protected $signature = 'notifications:prune-old';

    protected $description = 'أرشفة الإشعارات القديمة وحذف رموز الأجهزة غير المستخدمة';

    public function handle(): int
    {
        $now = CarbonImmutable::now();

        $notifications = $this->pruneNotifications(
            $now->subDays((int) config('notifications.notification_retention_days'))
        );

        $tokens = $this->pruneDeviceTokens(
            $now->subDays((int) config('notifications.stale_device_token_days'))
        );

        $this->info("تمت أرشفة {$notifications} إشعارًا وحذف {$tokens} رمز جهاز.");

        return self::SUCCESS;
    }

    /**
     * Soft-deletes notifications requested before the retention cutoff.
     *
     * Keyed on `requested_at` rather than `created_at`: it is the domain's own
     * statement of when the notification was raised, and the one a reader would
     * reason about.
     */
    private function pruneNotifications(CarbonImmutable $cutoff): int
    {
        return $this->deleteInBatches(
            fn (): Builder => Notification::query()->where('requested_at', '<', $cutoff)
        );
    }

    /**
     * Hard-deletes device tokens not seen since the cutoff.
     *
     * A token with no `last_seen_at` at all falls back to `created_at`.
     * DeviceTokenService always stamps `last_seen_at` on registration, so a null
     * means the row predates that path or was written directly — either way it
     * has never announced itself, and without the fallback it would sit in the
     * table for ever.
     */
    private function pruneDeviceTokens(CarbonImmutable $cutoff): int
    {
        return $this->deleteInBatches(fn (): Builder => DeviceToken::query()
            ->where(fn (Builder $query) => $query
                ->where('last_seen_at', '<', $cutoff)
                ->orWhere(fn (Builder $unseen) => $unseen
                    ->whereNull('last_seen_at')
                    ->where('created_at', '<', $cutoff))));
    }

    /**
     * @param  callable(): Builder  $query  A fresh builder each round, since the
     *                                      previous one's bindings are spent.
     */
    private function deleteInBatches(callable $query): int
    {
        $total = 0;

        do {
            $deleted = $query()->limit(self::BATCH_SIZE)->delete();
            $total += $deleted;
        } while ($deleted > 0);

        return $total;
    }
}

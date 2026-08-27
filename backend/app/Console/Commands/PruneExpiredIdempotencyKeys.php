<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

/**
 * Scheduling Spec §17 — "expired rows must be pruned; retention is 24 hours."
 *
 * The retention window is what makes a retry safe; past it, a key carries no
 * value and the table would otherwise grow without bound. Expiry is written on
 * each row at creation, so this only has to delete what has already lapsed.
 */
class PruneExpiredIdempotencyKeys extends Command
{
    protected $signature = 'idempotency:prune-expired';

    protected $description = 'حذف مفاتيح الطلبات المنتهية صلاحيتها';

    public function handle(): int
    {
        $deleted = IdempotencyKey::query()->expired()->delete();

        $this->info("تم حذف {$deleted} مفتاح منتهي الصلاحية.");

        return self::SUCCESS;
    }
}

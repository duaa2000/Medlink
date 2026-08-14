<?php

namespace App\Console\Commands;

use App\Models\Patient;
use Illuminate\Console\Command;

class PruneUnverifiedPatients extends Command
{
    protected $signature = 'patients:prune-unverified';

    protected $description = 'حذف سجلات المرضى غير المُتحقق منها بعد مرور فترة طويلة';

    public function handle(): int
    {
        $deleted = Patient::unverified()
            ->where('created_at', '<', now()->subHours(24))
            ->delete();

        $this->info("تم حذف {$deleted} سجل غير مُتحقق منه.");

        return self::SUCCESS;
    }
}
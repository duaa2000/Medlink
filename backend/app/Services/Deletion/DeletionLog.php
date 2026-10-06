<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The operational record of an admin deletion: who, what kind, how much.
 *
 * Deliberately a log line and not a table — the scheduling specification asks
 * for no audit trail (§19) and this adds none. It carries ids and counts only:
 * no names, phones, addresses or notes, so no personal or medical data lands in
 * the log files. Written after commit, so a rolled-back deletion leaves no line.
 */
class DeletionLog
{
    /**
     * @param  array<string, int>  $counts
     */
    public function record(string $entity, ?int $id, DeletionMode $mode, User $actor, array $counts): void
    {
        DB::afterCommit(static function () use ($entity, $id, $mode, $actor, $counts): void {
            Log::info('admin.deletion', [
                'entity' => $entity,
                'id' => $id,
                'mode' => $mode->value,
                'actor_id' => $actor->getKey(),
                'counts' => $counts,
            ]);
        });
    }
}

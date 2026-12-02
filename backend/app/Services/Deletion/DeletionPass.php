<?php

namespace App\Services\Deletion;

use App\Enums\DeletionMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One deletion: the mode and the single timestamp every row of the cascade
 * shares.
 *
 * The cascade of each service is written once, as a list of queries; the pass
 * decides how a query is applied, so soft and permanent deletion can never
 * drift into two different cascades. One shared `deleted_at` per deletion is
 * what lets a later restore tool undo exactly one deletion and nothing else.
 */
final readonly class DeletionPass
{
    public function __construct(
        public DeletionMode $mode,
        public CarbonImmutable $at,
    ) {}

    public static function begin(DeletionMode $mode): self
    {
        return new self($mode, CarbonImmutable::now());
    }

    /**
     * Applies the deletion to every row the query matches.
     *
     * Soft: stamps `deleted_at`. The soft-delete scope keeps already-trashed
     * rows out of the query, so something deleted last month keeps its original
     * timestamp. Permanent: removes the rows, trashed or not — a permanent
     * deletion leaves nothing behind.
     *
     * Neither path fires model events. That is deliberate: the rows are leaving
     * the queue entirely, and the only hook that matters here (`Visit::saving`,
     * which clears `queue_number` on a status change) has nothing left to do.
     *
     * @param  Builder<Model>  $query  a query on a SoftDeletes model
     */
    public function remove(Builder $query): int
    {
        return $this->mode->isPermanent()
            ? $query->withTrashed()->forceDelete()
            : $query->update(['deleted_at' => $this->at]);
    }
}

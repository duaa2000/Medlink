<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Scheduling Spec §17 — a stored request result, so a client retry after a
 * timeout returns the original outcome instead of creating a second booking.
 *
 * The row *is* the record of a completed request: its unique scope
 * (key + endpoint + clinic + actor) is what makes a replay recognisable, and
 * `request_hash` is what tells a genuine retry apart from a different request
 * reusing the same key by mistake.
 *
 * Only successful results are stored. A failed request leaves no row, so the
 * client may retry the same key — which is exactly the case the contract exists
 * to serve (§17, "failed request, before booking creation").
 */
#[Fillable([
    'key',
    'endpoint',
    'clinic_id',
    'actor_type',
    'actor_id',
    'request_hash',
    'response_status',
    'response_body',
    'expires_at',
])]
class IdempotencyKey extends Model
{
    /**
     * The table records when a row was created but never updates one: a stored
     * result is immutable, since rewriting it would be indistinguishable from
     * the duplicate the whole mechanism exists to prevent.
     */
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'response_status' => 'integer',
            'created_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * Rows past their retention window. Kept as a scope so the pruning command
     * and any expiry check cannot drift apart on what "expired" means.
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('expires_at', '<=', now());
    }
}

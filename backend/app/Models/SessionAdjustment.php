<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['session_visit_id', 'action', 'new_date', 'new_time', 'reason', 'occurred_at', 'resolved_at'])]
class SessionAdjustment extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'new_date' => 'date',
            'occurred_at' => 'datetime',
            'resolved_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function sessionVisit(): BelongsTo
    {
        return $this->belongsTo(SessionVisit::class);
    }

    public function adjustmentAffectedVisits(): HasMany
    {
        return $this->hasMany(AdjustmentAffectedVisit::class);
    }
}

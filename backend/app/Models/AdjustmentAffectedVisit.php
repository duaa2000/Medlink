<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['session_adjustment_id', 'visit_id', 'new_queue_number', 'new_session_visit_id'])]
class AdjustmentAffectedVisit extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'new_queue_number' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    public function sessionAdjustment(): BelongsTo
    {
        return $this->belongsTo(SessionAdjustment::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function newSessionVisit(): BelongsTo
    {
        return $this->belongsTo(SessionVisit::class, 'new_session_visit_id');
    }
}

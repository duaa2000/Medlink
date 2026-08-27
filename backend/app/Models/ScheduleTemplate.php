<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['clinic_id', 'day_of_week', 'start_time', 'end_time', 'max_patients', 'advance_booking_quota'])]
class ScheduleTemplate extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Total Appointment Capacity is mandatory: a template without one would
     * generate a session with no placement map (Scheduling Spec 6.3.2).
     * Mirrors the column default so an omitted value is the same number
     * whether the row is built here or by the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'max_patients' => 60,
    ];

    protected function casts(): array
    {
        return [
            'deleted_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function sessionVisits(): HasMany
    {
        return $this->hasMany(SessionVisit::class);
    }
}

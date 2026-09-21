<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'clinic_id',
    'session_visit_id',
    'clinic_patient_id',
    'queue_number',
    'sort_key',
    'status',
    'booked_at',
    'requested_slot_time',
    'called_at',
    'checked_in_at',
    'started_at',
    'ended_at',
    'cancellation_reason',
    'booked_by_staff_id',
    'attendee_name',
    'attendee_name_normalized',
    'booking_channel',
    'is_over_capacity',
])]
class Visit extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'booked_at' => 'datetime',
            // Scheduling Spec §12.2b — an input to Expected-Time derivation,
            // never read by placement, ordering, or capacity logic.
            'requested_slot_time' => 'datetime',
            'called_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_over_capacity' => 'boolean',
            'queue_number' => 'integer',
            // The internal ordering key (Scheduling Spec §8.2). A bigint in the
            // database because positions step by 1000; cast so comparisons and
            // gap arithmetic are never done on a string.
            'sort_key' => 'integer',
            'is_active' => 'boolean',
            'deleted_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function sessionVisit(): BelongsTo
    {
        return $this->belongsTo(SessionVisit::class);
    }

    public function clinicPatient(): BelongsTo
    {
        return $this->belongsTo(ClinicPatient::class);
    }

    public function bookedByStaff(): BelongsTo
    {
        return $this->belongsTo(ClinicStaff::class, 'booked_by_staff_id');
    }

    public function adjustmentAffectedVisits(): HasMany
    {
        return $this->hasMany(AdjustmentAffectedVisit::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }
}

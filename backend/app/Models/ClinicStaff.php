<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

// `is_active` is deliberately absent: it is a generated stored column
// (`IF(deleted_at IS NULL, 1, NULL)`) backing the unique index on
// (clinic_id, phone, is_active). MySQL rejects any write to it, so listing it
// here only made an always-failing operation look permitted.
#[Fillable(['clinic_id', 'doctor_id', 'role', 'full_name', 'phone', 'password', 'status'])]
#[Hidden(['password'])]
class ClinicStaff extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes;

    protected $table = 'clinic_staff';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'deleted_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function bookedVisits(): HasMany
    {
        return $this->hasMany(Visit::class, 'booked_by_staff_id');
    }

    /**
     * Registered FCM devices (NOTIFICATION_SYSTEM_PLAN.md §3.5).
     */
    public function deviceTokens(): MorphMany
    {
        return $this->morphMany(DeviceToken::class, 'owner');
    }
}

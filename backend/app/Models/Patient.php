<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['phone', 'full_name', 'date_of_birth', 'gender', 'governorate_id', 'phone_verified_at'])]
class Patient extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'is_active' => 'boolean',
            'deleted_at' => 'datetime',
            'phone_verified_at' => 'datetime',
        ];
    }

    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    public function otpCodes(): HasMany
    {
        return $this->hasMany(OtpCode::class);
    }

    public function clinicPatients(): HasMany
    {
        return $this->hasMany(ClinicPatient::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    /**
     * Registered FCM devices (NOTIFICATION_SYSTEM_PLAN.md §3.5). A patient may
     * hold several, or none — none simply means push cannot reach them yet.
     */
    public function deviceTokens(): MorphMany
    {
        return $this->morphMany(DeviceToken::class, 'owner');
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->whereNotNull('phone_verified_at');
    }

    public function scopeUnverified(Builder $query): Builder
    {
        return $query->whereNull('phone_verified_at');
    }

    public function isVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }
}

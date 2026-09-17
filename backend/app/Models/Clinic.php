<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'doctor_id',
    'governorate_id',
    'address_text',
    'latitude',
    'longitude',
    'contact_phone',
    'timezone',
    'examination_fee',
    'patient_notes',
    'show_phone_to_patients',
    'allow_patient_time_selection',
    'daily_booking_enabled',
    'standard_appointment_duration_minutes',
    'advance_booking_window_days',
    'daily_booking_opens_minutes_before',
    'daily_booking_opens_at',
    'daily_booking_opens_days_before',
    'daily_booking_closes_minutes_before',
    'status',
])]
class Clinic extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * `daily_booking_opens_at` is deliberately absent below. It is a bare
     * wall-clock time with no date to anchor a timezone conversion to, so it
     * stays the string the database holds — the same reasoning that leaves
     * SessionVisit::$start_time uncast.
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'examination_fee' => 'decimal:2',
            'show_phone_to_patients' => 'boolean',
            'allow_patient_time_selection' => 'boolean',
            'daily_booking_enabled' => 'boolean',
            'deleted_at' => 'datetime',
        ];
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function governorate(): BelongsTo
    {
        return $this->belongsTo(Governorate::class);
    }

    public function clinicStaff(): HasMany
    {
        return $this->hasMany(ClinicStaff::class);
    }

    public function scheduleTemplates(): HasMany
    {
        return $this->hasMany(ScheduleTemplate::class);
    }

    public function sessionVisits(): HasMany
    {
        return $this->hasMany(SessionVisit::class);
    }

    public function clinicPatients(): HasMany
    {
        return $this->hasMany(ClinicPatient::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }
}

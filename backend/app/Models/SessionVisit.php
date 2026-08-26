<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// `actual_started_at` and `accumulated_delay_seconds` are deliberately absent.
// Both are operational state owned by the session lifecycle and delay services,
// never by request input: `actual_started_at` is the single fact gating whether
// patients are told examinations have begun (Spec §7.6), and `accumulated_delay_seconds`
// must only ever move in one direction (§12.3). Keeping them out of mass
// assignment means no controller can set either by accident, however the
// request body is shaped. Their writers assign them explicitly.
#[Fillable([
    'clinic_id',
    'schedule_template_id',
    'session_date',
    'start_time',
    'end_time',
    'max_patients',
    'advance_booking_quota',
    'consultation_duration_minutes',
    'is_over_capacity',
    'status',
])]
class SessionVisit extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Mirrors the column default so a freshly instantiated session reports the
     * same `Δ` as one read back from the database. Without it the attribute is
     * null in memory until the row is reloaded, and `Δ + slip` on a
     * just-created session would silently evaluate against null (Spec §12.3).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'accumulated_delay_seconds' => 0,
        // Mandatory, and mirrored here for the same reason: a session with
        // no capacity has no placement map (Scheduling Spec 6.3.2).
        'max_patients' => 60,
    ];

    protected function casts(): array
    {
        return [
            'is_over_capacity' => 'boolean',
            // Spec §7.6. Null means the session has not been started — never
            // inferred from the clock, so `session_date`/`start_time` say
            // nothing about it. Those two stay uncast strings on purpose: the
            // API contract renders them as `YYYY-MM-DD` and `HH:MM`, and
            // `start_time` is a SQL TIME that a datetime cast would wrongly
            // attach to today's date rather than to `session_date`.
            'actual_started_at' => 'datetime',
            'accumulated_delay_seconds' => 'integer',
            'consultation_duration_minutes' => 'integer',
            'is_active' => 'boolean',
            'deleted_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function scheduleTemplate(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function sessionAdjustments(): HasMany
    {
        return $this->hasMany(SessionAdjustment::class);
    }

    /**
     * `D` — the consultation duration this session's schedule is built on
     * (Scheduling Spec §12.1).
     *
     * Read from the session's own snapshot, taken when the session was
     * materialized, so a clinic shortening its standard duration mid-session
     * cannot compute earlier times for appointments already published (§12.6).
     * Sessions created before that column existed have no snapshot and fall
     * back to the clinic's current setting; filling those rows in would invent
     * a history they never had.
     *
     * Lives on the model because every reader of `D` must get the same answer:
     * the delay accumulator, the placement map, and Expected Time all derive
     * from it, and two of them disagreeing would show one time to staff and
     * another to the patient.
     */
    public function consultationDurationMinutes(): int
    {
        return (int) ($this->consultation_duration_minutes
            ?? $this->clinic?->standard_appointment_duration_minutes
            ?? 15);
    }
}

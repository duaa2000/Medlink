<?php

namespace App\Models;

use App\Enums\VisitStatus;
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

    /**
     * Scheduling Spec §8.3.2 (v8) — a visit that leaves its place (cancelled,
     * no-show, postponed away) gives up its `queue_number`: the number belongs
     * to the place, and goes to whoever occupies it next.
     *
     * Enforced on the model rather than in each caller so that no path — a
     * staff cancellation, a postponement, a template cascade, an admin edit —
     * can vacate a place and forget to release its number. The row keeps its
     * `sort_key`, which is what keeps the place itself part of the queue.
     */
    protected static function booted(): void
    {
        static::saving(static function (Visit $visit): void {
            $leavesItsPlaceByStatus = $visit->isDirty('status')
                && in_array($visit->status, VisitStatus::vacating(), true);

            // Scheduling Spec v11 §10 — a patient examined out of turn gives up
            // the place they held while staying `in_progress`, so the status
            // above cannot tell it; the release marker does.
            $leavesItsPlaceByRelease = $visit->isDirty('place_released_at')
                && $visit->place_released_at !== null;

            if ($leavesItsPlaceByStatus || $leavesItsPlaceByRelease) {
                $visit->queue_number = null;
            }
        });
    }

    /**
     * Whether this row occupies its place (its `sort_key`) in the queue.
     *
     * False once the appointment was cancelled, became a no-show or was
     * postponed away (Spec §8.3.2), and also once the patient was examined out
     * of turn and released the place (Spec v11 §10). In every case the row stays
     * as a record and keeps its key as the memory of where it sat, but the place
     * is a hole until a booking takes it. The single answer to "is this place
     * taken?" — mirrored in the database by the generated `holds_place` column.
     */
    public function holdsItsPlace(): bool
    {
        return $this->place_released_at === null
            && ! in_array($this->status, VisitStatus::vacating(), true);
    }

    /**
     * The name staff see for this appointment: whoever is attending, otherwise
     * the account holder.
     */
    public function displayName(): ?string
    {
        return $this->attendee_name ?? $this->clinicPatient?->patient?->full_name;
    }

    protected function casts(): array
    {
        return [
            'booked_at' => 'datetime',
            // Scheduling Spec v11 §10 — when the patient gave up their place by
            // being examined out of turn. Never mass-assignable.
            'place_released_at' => 'datetime',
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

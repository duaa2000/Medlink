<?php

namespace App\Models;

use App\Enums\NotificationChannel;
use App\Enums\NotificationPurpose;
use App\Enums\NotificationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

/**
 * The record that one notification was requested, and what became of it
 * (NOTIFICATION_SYSTEM_PLAN.md §3.6).
 *
 * Also the deduplication ledger: `dedupe_key` is uniquely indexed, so inserting
 * the row *is* the claim that this notification has not already been sent. Every
 * rule in §2 — the 30-minute delay buckets, the 15- and 7-minute staff repeat
 * buckets, the actor and recipient variants of a cancellation — is expressed as
 * a different key, never as a different mechanism.
 */
#[Fillable([
    'clinic_id',
    'patient_id',
    'clinic_staff_id',
    'visit_id',
    'purpose',
    'channel',
    'status',
    'sent_at',
    'provider_message_id',
    'failure_reason',
    'dedupe_key',
    'requested_at',
])]
class Notification extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'purpose' => NotificationPurpose::class,
            'channel' => NotificationChannel::class,
            'status' => NotificationStatus::class,
            'requested_at' => 'datetime',
            'sent_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function clinicStaff(): BelongsTo
    {
        return $this->belongsTo(ClinicStaff::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /**
     * The recipient, whichever kind this notification has.
     */
    public function recipient(): Patient|ClinicStaff
    {
        $recipient = $this->patient ?? $this->clinicStaff;

        if ($recipient === null) {
            throw new LogicException("Notification {$this->id} has no recipient.");
        }

        return $recipient;
    }

    /**
     * Exactly one recipient column is set.
     *
     * Enforced here rather than by a CHECK constraint because MySQL's is not
     * portable to the SQLite some tooling uses, and a half-enforced constraint
     * is worse than one stated in a single readable place. The write path goes
     * through NotificationLedger, which asserts this before every insert.
     */
    public function hasExactlyOneRecipient(): bool
    {
        return ($this->patient_id === null) !== ($this->clinic_staff_id === null);
    }
}

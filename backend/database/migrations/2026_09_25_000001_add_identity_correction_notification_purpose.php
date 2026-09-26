<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One new `notifications.purpose` value for the patient-facing notice sent
 * when a staff-directed phone correction relinks a visit away from a patient
 * it was mistakenly attached to.
 *
 * Its own value rather than reusing an existing one, for the same structural
 * reason every prior addition here gives: one purpose per NotificationType.
 */
return new class extends Migration
{
    private const EXISTING = [
        'reminder',
        'confirmation_24h',
        'queue_update',
        'emergency_notice',
        'cancellation',
        'booking_confirmation',
        'staff_patient_cancelled',
        'staff_consultation_open',
        'staff_session_not_started',
        'staff_capacity_reached',
        'reminder_30m',
        'postponement',
        'staff_postponement',
        'schedule_template_change',
    ];

    private const ADDED = 'identity_correction';

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', [...self::EXISTING, self::ADDED])->change();
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', self::EXISTING)->change();
        });
    }
};

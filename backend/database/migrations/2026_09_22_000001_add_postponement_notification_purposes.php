<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two new `notifications.purpose` values, for P9 (NOTIFICATION_SYSTEM_PLAN.md
 * §2.1, §7.1 — deferral lifted by product decision).
 *
 * One type per recipient class, same shape as the Cancellation /
 * StaffPatientCancelled split: `postponement` for the patient whose
 * appointment moved, `staff_postponement` for the clinic. Both cover the
 * same-day and different-day path alike — the payload's `is_different_day`
 * flag is what distinguishes them, not a separate purpose, keeping one
 * dedupe/read shape for both.
 *
 * Additive and reversible on the same terms as
 * 2026_09_18_000001_add_reminder_30m_notification_purpose.php.
 */
return new class extends Migration
{
    /** The enum as it stood before this migration. @var list<string> */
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
    ];

    /** @var list<string> */
    private const ADDED = ['postponement', 'staff_postponement'];

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', [...self::EXISTING, ...self::ADDED])->change();
        });
    }

    public function down(): void
    {
        DB::table('notifications')->whereIn('purpose', self::ADDED)->delete();

        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', self::EXISTING)->change();
        });
    }
};

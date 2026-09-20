<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One new `notifications.purpose` value, for the half-hour reminder
 * (NOTIFICATION_SYSTEM_PLAN.md §2.1 P3a).
 *
 * That reminder is what replaced calling the patient in (Scheduling Spec
 * §7.6a): nobody announces their turn, so the notice half an hour before their
 * Expected Time is the clinic's only prompt to set off.
 *
 * It needs a purpose of its own rather than sharing `reminder` with the
 * two-hour notice, because one purpose per NotificationType is a structural
 * rule of this table, asserted by NotificationConfigurationTest. Sharing one
 * would also make every reader that groups by purpose — the ledger, the
 * patient's notification list — unable to tell the two reminders apart.
 *
 * Additive and reversible: no existing row holds the new value, so `down()`
 * restores the previous enum exactly. It deletes any row written under the new
 * value first, since MySQL would otherwise coerce it to an empty string rather
 * than fail.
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
    ];

    private const ADDED = 'reminder_30m';

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', [...self::EXISTING, self::ADDED])->change();
        });
    }

    public function down(): void
    {
        DB::table('notifications')->where('purpose', self::ADDED)->delete();

        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('purpose', self::EXISTING)->change();
        });
    }
};

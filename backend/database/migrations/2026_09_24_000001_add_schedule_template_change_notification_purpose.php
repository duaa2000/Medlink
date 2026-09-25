<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
    ];

    private const ADDED = 'schedule_template_change';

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

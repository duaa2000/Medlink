<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduling Spec §12.2b — the literal clock time a staff-directed request
 * asked for, used as-is (no Δ term) as that visit's own `nominal_slot_time`
 * (see ExpectedTimeCalculator::cascadingStartTimes()).
 *
 * Nullable, additive, populated only when the creating request carried an
 * explicit `requestedTime`/`targetTime` — never for an ordinary forward-search
 * (route c) booking, which is every patient booking and most staff bookings.
 *
 * This is an *input* to the Expected Time derivation, not the derivation's
 * output — §20.2 F5 ("no stored Expected Time") is not violated, the same way
 * `plannedStart` and `D` are stored inputs to the same formula. It must never
 * be read by placement, ordering, or capacity logic (spec §12.7 rule 9,
 * CLAUDE.md §6: "`appointment_time` must not become a hidden source of
 * truth") — it is consumed only by the Expected-Time calculator, strictly
 * after placement has already decided `sort_key`/`queue_number`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dateTime('requested_slot_time')->nullable()->after('booked_at');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn('requested_slot_time');
        });
    }
};

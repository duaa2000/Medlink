<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §4.1 — duplicate-attendee check.
     *
     * One account (clinic_patient_id) may hold more than one active booking
     * in the same session only if each is for a different attendee. The
     * previous constraint `v_sv_cp_uq` on (session_visit_id, clinic_patient_id,
     * is_active) blocked this unconditionally, regardless of attendee — it is
     * replaced here with a version scoped to the normalized attendee name.
     *
     * `attendee_name_normalized` is written by the application (BookingService),
     * never left null in practice: it is always the fuzzy-normalized attendee
     * name, or the account's own normalized registered name when `attendee_name`
     * is null (Spec §4.1, "NULL attendee_name compares against the account's
     * own registered name"). This is deliberate — MySQL does not treat two
     * NULLs as equal under a unique index, so leaving it null for self-bookings
     * would silently defeat the constraint for exactly the case it must cover.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('attendee_name_normalized', 255)->nullable()->after('attendee_name');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_cp_uq');
            $table->unique(
                ['session_visit_id', 'clinic_patient_id', 'attendee_name_normalized', 'is_active'],
                'v_sv_cp_an_uq'
            );
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_cp_an_uq');
            $table->unique(['session_visit_id', 'clinic_patient_id', 'is_active'], 'v_sv_cp_uq');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn('attendee_name_normalized');
        });
    }
};

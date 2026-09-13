<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let a cancelled appointment be re-booked in the same session.
     *
     * `v_sv_cp_an_uq` enforces Spec §4.1 — one account may not hold two active
     * bookings for the same attendee in one session. It was scoped to
     * `is_active`, which is `deleted_at`-based, so a **cancelled** row still
     * counted. Two consequences, both wrong:
     *
     *  - A patient who cancels and re-books in the same session gets a
     *    `UniqueConstraintViolationException` — a 500 — where the application's
     *    own check (`status != cancelled`, BookingService) had already allowed
     *    it. The database and the service disagreed about what "active" means.
     *  - Same-day postponement is impossible, because it needs the original row
     *    to stay as a cancelled placeholder holding its internal key while a
     *    second row takes the later position (§11a.1).
     *
     * **`is_active` itself is deliberately left alone.** Redefining it would
     * have been the small-looking fix and would have been a serious one: three
     * other indexes depend on it, and two of them are load-bearing —
     * `v_sv_qn_uq` makes a cancelled row keep reserving its `queue_number`, and
     * `v_sv_sk_uq` makes it keep reserving its internal key. Those reservations
     * are exactly what stop a number being reused and stop the queue advancing
     * into a vacated slot (§11, §13). So a second generated column is
     * introduced for this one index instead, and the distinction is now
     * explicit: `is_active` means *not deleted*, `is_live` means *not deleted
     * and not cancelled*.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->boolean('is_live')
                ->storedAs("IF(deleted_at IS NULL AND status <> 'cancelled', 1, NULL)")
                ->after('is_active');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_cp_an_uq');
            $table->unique(
                ['session_visit_id', 'clinic_patient_id', 'attendee_name_normalized', 'is_live'],
                'v_sv_cp_an_uq'
            );
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_cp_an_uq');
            $table->unique(
                ['session_visit_id', 'clinic_patient_id', 'attendee_name_normalized', 'is_active'],
                'v_sv_cp_an_uq'
            );
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn('is_live');
        });
    }
};

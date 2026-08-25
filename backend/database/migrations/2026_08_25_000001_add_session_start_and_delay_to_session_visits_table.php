<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §20.1 items 6, 7 and 8 — the three facts a session needs
     * once starting it is an explicit staff action rather than a clock event.
     *
     * `actual_started_at` (§7.6) is the core new fact: the moment a clinic
     * employee confirmed the doctor began examining patients. NULL means the
     * session has not started, whatever the time of day, and the planned start
     * (`session_date` + `start_time`) says nothing about it. It is not derivable
     * from any existing column — a human attestation has no other source.
     *
     * It deliberately records *when*, never *who*: §19 requires no audit trail
     * for this action, and §20.2 F3 forbids `started_by_staff_id` outright.
     *
     * `accumulated_delay_seconds` is the operational delay `Δ` (§12.3), seeded
     * by the frozen pre-start delay at start (§12.3a) and grown afterwards by
     * consultation slip and interruption duration. `Δ` is monotonically
     * non-decreasing and starts at zero, so the column is unsigned and NOT NULL
     * with a zero default — the database itself then rejects the one state the
     * invariant forbids. Replaying it from completion times and pause rows on
     * every read would be an unbounded scan on a hot patient-facing endpoint,
     * and the frozen pre-start component has no other record once the session
     * has started.
     *
     * `consultation_duration_minutes` snapshots the clinic's
     * `standard_appointment_duration_minutes` when the session is materialized
     * (§12.1). This is not a convenience: `D` is the one input to
     * `initial_expected_time = S + (p − 1) × D` that could otherwise *shrink*,
     * and a shrinking `D` would compute earlier Expected Times for appointments
     * already published, violating the never-earlier rule (§12.6). Freezing it
     * per session closes that hole at the source.
     *
     * Nullable, so existing sessions need no backfill: a NULL means "created
     * before this column existed" and readers fall back to the clinic's current
     * value. Backfilling it with today's clinic setting would invent a history
     * those sessions never had.
     *
     * **No index is added.** `(clinic_id, session_date)` already exists and
     * narrows any realistic query to the one or two sessions a clinic runs that
     * day; filtering those on `actual_started_at` is trivial. An index carrying
     * it would cost write throughput to save nothing measurable.
     *
     * **No new `status` value.** The enum stays `open, paused, completed,
     * cancelled`. Started-ness is derived as
     * `status IN ('open','paused') AND actual_started_at IS NOT NULL`, which
     * avoids a raw ALTER on a MySQL enum and leaves the existing `open ⇄ paused`
     * transitions and their tests untouched.
     */
    public function up(): void
    {
        Schema::table('session_visits', function (Blueprint $table) {
            $table->dateTime('actual_started_at')->nullable()->after('status');
            $table->unsignedInteger('accumulated_delay_seconds')->default(0)->after('actual_started_at');
            $table->unsignedSmallInteger('consultation_duration_minutes')->nullable()->after('accumulated_delay_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('session_visits', function (Blueprint $table) {
            $table->dropColumn([
                'actual_started_at',
                'accumulated_delay_seconds',
                'consultation_duration_minutes',
            ]);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §14.2 — external interruption duration.
     *
     * The interruption's duration is computed automatically as
     * `resolved_at - occurred_at`, not entered manually. `session_adjustments`
     * already carries both columns (occurred_at: dateTime, useCurrent();
     * resolved_at: dateTime, nullable) — no new duration column is needed.
     * `SessionLifecycleService::pause()` will insert a row with
     * action='pause', occurred_at=now(); `resume()` will locate that session's
     * latest unresolved pause row and set resolved_at=now(), from which the
     * duration is computed once and applied to Δ exactly once (Spec §12.3,
     * §14.2) — independent of the general slip-detection path in §12.2.
     *
     * MySQL cannot append an enum value in place without redefining the full
     * enum, hence the raw ALTER below rather than a Blueprint `enum()` call.
     */
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE session_adjustments MODIFY COLUMN action ".
            "ENUM('postpone_selected', 'postpone_day', 'cancel_day', 'pause') NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement(
            "ALTER TABLE session_adjustments MODIFY COLUMN action ".
            "ENUM('postpone_selected', 'postpone_day', 'cancel_day') NOT NULL"
        );
    }
};

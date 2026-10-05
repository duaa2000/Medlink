<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec v11 — a patient examined out of turn gives up their place.
     *
     * "Examine now" on a patient who has others waiting ahead of them makes
     * that patient the current one and releases the place they held: it becomes
     * a vacated place (§8.3.2) that still reserves one consultation duration and
     * can be taken by the next booking, while the patient stays in the room as
     * the very same row — same id, same history, same `visit.changed` stream.
     *
     * `place_released_at` is that fact. It is not a status: the patient is
     * still `in_progress`, then `completed`, exactly like anyone else. The
     * `Visit` model clears `queue_number` when it is set, as it does for a
     * cancelled or no-show visit, and `sort_key` stays as the memory of the
     * place.
     *
     * **A second generated column, not a wider `is_live`.** `is_live` also
     * guards the one-booking-per-attendee rule (`v_sv_cp_an_uq`), and a patient
     * who is being examined must keep blocking a duplicate of themselves.
     * `holds_place` answers a different question — does this row occupy its
     * internal key? — and is what `v_sv_sk_uq` is re-scoped to, so the new
     * occupant of a released place can take the same key. A key still has at
     * most one occupant at a time.
     *
     * **`down()` cannot always run.** Once a released place has a new occupant
     * two rows share one key, which the previous index would reject. Roll back
     * only while no place has been released, or after resolving those rows by
     * hand.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dateTime('place_released_at')->nullable()->after('requested_slot_time');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_sk_uq');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->boolean('holds_place')
                ->storedAs(
                    "IF(deleted_at IS NULL AND status NOT IN ('cancelled', 'no_show') AND place_released_at IS NULL, 1, NULL)"
                )
                ->after('is_live');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->unique(['session_visit_id', 'sort_key', 'holds_place'], 'v_sv_sk_uq');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_sk_uq');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->unique(['session_visit_id', 'sort_key', 'is_live'], 'v_sv_sk_uq');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn(['holds_place', 'place_released_at']);
        });
    }
};

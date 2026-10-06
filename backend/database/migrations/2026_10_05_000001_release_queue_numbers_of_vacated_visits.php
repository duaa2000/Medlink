<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Scheduling Spec v8 §8.3.2 — a cancelled, no-show or postponed-away visit
     * is a record only: it keeps its `sort_key` (the memory of its place) but no
     * longer holds a `queue_number`, which belongs to the place and goes to its
     * next occupant. From now on the `Visit` model releases the number whenever
     * a visit is saved into one of those statuses; this brings the rows that
     * were vacated before that rule existed into line with it.
     *
     * No schema change. `v_sv_qn_uq` stays scoped to `is_active` — MySQL allows
     * any number of NULLs under a unique index, so released numbers never
     * collide. The uniqueness it guards still holds, because a number now has at
     * most one holder: the live visit that occupies its place.
     *
     * **Irreversible.** The numbers are not kept anywhere else, so `down()` has
     * nothing to restore; take a database backup before running this against
     * data that matters.
     */
    public function up(): void
    {
        DB::table('visits')
            ->whereIn('status', ['cancelled', 'no_show'])
            ->whereNotNull('queue_number')
            ->update(['queue_number' => null]);
    }

    public function down(): void
    {
        // Intentionally empty — see the class note.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec v7 §8.3 (proposed) — let a no-time-specified booking
     * (route (c) only) reuse the exact position a `cancelled`, `no_show`, or
     * same-day-postponed-away visit vacated.
     *
     * `v_sv_sk_uq` was scoped to `(session_visit_id, sort_key, is_active)`, and
     * `is_active` is `deleted_at`-based — a cancelled-but-undeleted visit still
     * counts, so it blocked a live replacement from ever taking its exact
     * `sort_key`. That was deliberate under v6 (see the migration that
     * introduced `is_live`, `2026_09_12_000001`): the reservation is what stops
     * a vacated slot being handed back to the queue. v7 relaxes it, for route
     * (c) only — enforced in application code
     * (`PositionClaimService`/`SessionPlacementBuilder`), not by this index —
     * by re-scoping `v_sv_sk_uq` to `is_live`, the same generated column
     * `v_sv_cp_an_uq` already uses.
     *
     * `is_live` itself is widened from "not deleted and not cancelled" to "not
     * deleted and not cancelled and not no_show", since a no-show position is
     * being made reusable too (v7 §8.3, §11). This also affects
     * `v_sv_cp_an_uq` (attendee uniqueness): a no-show visit's attendee name
     * becomes bookable again by the same account in the same session, not only
     * a cancelled visit's — a named, deliberate consequence, not a side effect
     * discovered later (v7 redline, §4.1).
     *
     * `v_sv_qn_uq` (queue_number uniqueness) is deliberately left untouched,
     * still scoped to `is_active` — a cancelled/no_show/postponed-away visit
     * must keep exclusive, permanent claim to its own `queue_number` (§11,
     * invariant 10) even though its `sort_key` can now be reused. See
     * `docs/SCHEDULING_ALGORITHM_SPECIFICATION.md` §20.3 G5.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_sk_uq');
        });

        DB::statement(
            "ALTER TABLE visits MODIFY is_live BOOLEAN AS "
            ."(IF(deleted_at IS NULL AND status NOT IN ('cancelled', 'no_show'), 1, NULL)) STORED"
        );

        Schema::table('visits', function (Blueprint $table) {
            $table->unique(['session_visit_id', 'sort_key', 'is_live'], 'v_sv_sk_uq');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_sk_uq');
        });

        DB::statement(
            "ALTER TABLE visits MODIFY is_live BOOLEAN AS "
            ."(IF(deleted_at IS NULL AND status <> 'cancelled', 1, NULL)) STORED"
        );

        Schema::table('visits', function (Blueprint $table) {
            $table->unique(['session_visit_id', 'sort_key', 'is_active'], 'v_sv_sk_uq');
        });
    }
};

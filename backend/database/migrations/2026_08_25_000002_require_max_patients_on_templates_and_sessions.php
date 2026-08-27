<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Total Appointment Capacity `C` becomes mandatory.
     *
     * `max_patients` was nullable on both tables, and a NULL meant "unlimited".
     * That state is now removed: Scheduling Spec §6.3.2 defines the placement
     * map as `distribute(Q, C − Q)`, which has no value without `C`, so an
     * unlimited session had no map and no way to place a booking. Rather than
     * invent a rule for it, the state itself is gone — every session has a
     * finite capacity and therefore a well-defined map.
     *
     * The default of 60 applies wherever a row is created without an explicit
     * value, so neither the API nor a seeder can reintroduce a capacity-less
     * session by omission.
     *
     * Existing NULLs are backfilled to the same default before the column is
     * tightened, since MySQL will not otherwise accept the NOT NULL change.
     */
    private const DEFAULT_CAPACITY = 60;

    public function up(): void
    {
        foreach (['schedule_templates', 'session_visits'] as $table) {
            DB::table($table)->whereNull('max_patients')->update([
                'max_patients' => self::DEFAULT_CAPACITY,
            ]);
        }

        Schema::table('schedule_templates', function (Blueprint $table) {
            $table->smallInteger('max_patients')->default(self::DEFAULT_CAPACITY)->nullable(false)->change();
        });

        Schema::table('session_visits', function (Blueprint $table) {
            $table->smallInteger('max_patients')->default(self::DEFAULT_CAPACITY)->nullable(false)->change();
        });
    }

    /**
     * Reverting restores nullability, but not which rows were originally NULL —
     * that information is destroyed by the backfill above and cannot be
     * recovered. A rolled-back database therefore has every previously
     * unlimited session pinned at the default instead.
     */
    public function down(): void
    {
        Schema::table('schedule_templates', function (Blueprint $table) {
            $table->smallInteger('max_patients')->nullable()->default(null)->change();
        });

        Schema::table('session_visits', function (Blueprint $table) {
            $table->smallInteger('max_patients')->nullable()->default(null)->change();
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §8 — the internal ordering key.
     *
     * `sort_key` is the sole authority for queue order (Spec §8.1); `queue_number`
     * remains an identifier only and is never sorted on. Derived from the claimed
     * position in fixed steps of 1000 when the booking is created
     * (Spec §8.2: position p -> p * 1000), leaving room
     * for up to 3 gap insertions between any two originally-adjacent entries
     * (Spec §8.5) without ever exhausting the gap — no rebalance mechanism
     * exists or is needed (Spec §8.2).
     *
     * `bigInteger`, not `smallInteger`: with a step of 1000 and up to 1000
     * capacity positions, values approach 1,000,000 and would overflow a
     * smallInteger's signed 16-bit range (max 32767).
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->bigInteger('sort_key')->nullable()->after('queue_number');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->unique(['session_visit_id', 'sort_key', 'is_active'], 'v_sv_sk_uq');
            $table->index(['session_visit_id', 'sort_key'], 'v_sv_sk_idx');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('v_sv_sk_uq');
            $table->dropIndex('v_sv_sk_idx');
            $table->dropColumn('sort_key');
        });
    }
};

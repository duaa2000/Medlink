<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §5: `queue_number` is assigned at booking creation
     * wherever a numbered position can be claimed. It is NULL in one case
     * only — a patient inserted between two appointments that already hold
     * numbers, who has no number of their own to take and receives one when
     * they are called. No provisional/placeholder number is ever stored.
     *
     * The existing unique index `v_sv_qn_uq` on
     * (session_visit_id, queue_number, is_active) is left untouched: MySQL
     * permits multiple NULLs under a unique index, so nullability does not
     * require dropping and recreating that constraint.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->smallInteger('queue_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->smallInteger('queue_number')->nullable(false)->change();
        });
    }
};

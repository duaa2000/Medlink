<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('adjustment_affected_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_adjustment_id')->constrained('session_adjustments')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete()->cascadeOnUpdate();
            $table->smallInteger('new_queue_number')->nullable();
            $table->foreignId('new_session_visit_id')->nullable()->constrained('session_visits')->nullOnDelete()->cascadeOnUpdate();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['session_adjustment_id', 'visit_id']);
            $table->index('visit_id');
            $table->index('new_session_visit_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('adjustment_affected_visits');
    }
};

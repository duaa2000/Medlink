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
        Schema::create('session_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_visit_id')->constrained('session_visits')->cascadeOnDelete()->cascadeOnUpdate();
            $table->enum('action', ['postpone_selected', 'postpone_day', 'cancel_day']);
            $table->date('new_date')->nullable();
            $table->time('new_time')->nullable();
            $table->string('reason', 255)->nullable();
            $table->dateTime('occurred_at')->useCurrent();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['session_visit_id', 'occurred_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('session_adjustments');
    }
};

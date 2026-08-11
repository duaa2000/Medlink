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
        Schema::create('session_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('schedule_template_id')->nullable()->constrained('schedule_templates')->nullOnDelete()->cascadeOnUpdate();
            $table->date('session_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->smallInteger('max_patients')->nullable();
            $table->smallInteger('advance_booking_quota')->nullable();
            $table->enum('status', ['open', 'paused', 'completed', 'cancelled'])->default('open');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['clinic_id', 'session_date', 'start_time', 'deleted_at']);
            $table->unique(['clinic_id', 'id']);
            $table->index(['clinic_id', 'session_date']);
            $table->index('schedule_template_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('session_visits');
    }
};

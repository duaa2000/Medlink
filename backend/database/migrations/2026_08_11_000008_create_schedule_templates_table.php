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
        Schema::create('schedule_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->enum('day_of_week', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);
            $table->time('start_time');
            $table->time('end_time');
            $table->smallInteger('max_patients')->nullable();
            $table->smallInteger('advance_booking_quota')->nullable();
            $table->smallInteger('daily_booking_opens_minutes_before')->nullable();
            $table->smallInteger('daily_booking_closes_minutes_before')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['clinic_id', 'id']);
            $table->index(['clinic_id', 'day_of_week']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_templates');
    }
};

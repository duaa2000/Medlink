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
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('session_visit_id');
            $table->unsignedBigInteger('clinic_patient_id');
            $table->smallInteger('queue_number');
            $table->enum('status', ['booked', 'called', 'in_progress', 'completed', 'no_show', 'cancelled', 'deferred'])->default('booked');
            $table->dateTime('booked_at')->nullable();
            $table->dateTime('called_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->foreignId('booked_by_staff_id')->nullable()->constrained('clinic_staff')->nullOnDelete()->cascadeOnUpdate();
            $table->string('attendee_name', 255)->nullable();
            $table->enum('booking_channel', ['advance', 'daily'])->default('advance');
            $table->boolean('is_over_capacity')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->boolean('is_active')->storedAs('IF(deleted_at IS NULL, 1, NULL)');

            $table->foreign(['clinic_id', 'session_visit_id'])
                ->references(['clinic_id', 'id'])
                ->on('session_visits')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();

            $table->foreign(['clinic_id', 'clinic_patient_id'])
                ->references(['clinic_id', 'id'])
                ->on('clinic_patient')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->foreign(['clinic_id', 'visit_type_id'])
                ->references(['clinic_id', 'id'])
                ->on('visit_types')
                ->restrictOnDelete()
                ->cascadeOnUpdate();

            $table->unique(['session_visit_id', 'queue_number', 'is_active']);
            $table->unique(['session_visit_id', 'clinic_patient_id', 'is_active']);
            $table->index(['session_visit_id', 'status', 'queue_number']);
            $table->index(['clinic_id', 'clinic_patient_id']);
            $table->index(['clinic_id', 'visit_type_id']);
            $table->index('booked_by_staff_id');
            $table->index(['session_visit_id', 'booking_channel', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('visits');
    }
};

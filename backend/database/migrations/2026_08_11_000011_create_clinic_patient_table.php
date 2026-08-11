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
        Schema::create('clinic_patient', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete()->cascadeOnUpdate();
            $table->decimal('no_show_score', 5, 2)->default(0.00);
            $table->dateTime('first_visit_at')->nullable();
            $table->enum('status', ['active', 'banned'])->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['clinic_id', 'patient_id', 'deleted_at']);
            $table->unique(['clinic_id', 'id']);
            $table->index('patient_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('clinic_patient');
    }
};

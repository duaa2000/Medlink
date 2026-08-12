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
        Schema::create('clinics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('governorate_id')->nullable()->constrained('governorates')->nullOnDelete()->cascadeOnUpdate();
            $table->string('address_text', 255)->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('timezone', 64)->default('Asia/Damascus');
            $table->decimal('examination_fee', 10, 2)->nullable();
            $table->text('patient_notes')->nullable();
            $table->boolean('show_phone_to_patients')->default(true);
            $table->boolean('allow_patient_time_selection')->default(false);
            $table->boolean('daily_booking_enabled')->default(true);
            $table->unsignedSmallInteger('standard_appointment_duration_minutes')->default(15);
            $table->unsignedSmallInteger('advance_booking_window_days')->default(7);
            $table->unsignedSmallInteger('daily_booking_opens_minutes_before')->nullable();
            $table->unsignedSmallInteger('daily_booking_closes_minutes_before')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->index('doctor_id');
            $table->index('governorate_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('clinics');
    }
};

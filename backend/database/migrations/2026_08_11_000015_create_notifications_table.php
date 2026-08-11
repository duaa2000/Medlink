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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete()->cascadeOnUpdate();
            $table->enum('purpose', ['reminder', 'confirmation_24h', 'queue_update', 'emergency_notice', 'cancellation']);
            $table->dateTime('requested_at')->useCurrent();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['patient_id', 'requested_at']);
            $table->index('visit_id');
            $table->index('clinic_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};

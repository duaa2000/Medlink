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
        Schema::create('schedule_template_visit_type', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_template_id')->constrained('schedule_templates')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('visit_type_id')->constrained('visit_types')->cascadeOnDelete()->cascadeOnUpdate();
            $table->dateTime('created_at')->useCurrent();

            $table->unique(['schedule_template_id', 'visit_type_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_template_visit_type');
    }
};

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
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->string('full_name', 150);
            $table->string('email', 150)->nullable();
            $table->foreignId('specialization_id')->nullable()->constrained()->nullOnDelete()->cascadeOnUpdate();
            $table->string('photo_path', 255)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
            $table->softDeletes();
            $table->boolean('is_active')->storedAs('IF(deleted_at IS NULL, 1, NULL)');

            $table->unique(['phone', 'is_active']);
            $table->index('specialization_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('doctors');
    }
};

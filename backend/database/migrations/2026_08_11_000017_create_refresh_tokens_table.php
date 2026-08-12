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
        Schema::create('refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('tokenable_type');
            $table->unsignedBigInteger('tokenable_id');
            $table->string('token_hash', 64)->unique();
            $table->string('device_name', 150)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->unsignedBigInteger('last_access_token_id')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('last_access_token_id')
                ->references('id')
                ->on('personal_access_tokens')
                ->nullOnDelete()
                ->cascadeOnUpdate();

            $table->index(['tokenable_type', 'tokenable_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('refresh_tokens');
    }
};

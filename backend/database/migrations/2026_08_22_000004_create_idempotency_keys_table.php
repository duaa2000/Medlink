<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduling Spec §17 — Idempotency-Key contract.
     *
     * Scope: endpoint + clinic + authenticated actor (Spec §17 table, "Scope"
     * row). Same key + same payload (matched via request_hash) returns the
     * original response; same key + different payload returns 409 Conflict
     * without modifying the original. Retention: 24 hours (Spec §17, "Retention").
     *
     * A separate table, not a column on `visits`: a key may be submitted and
     * need to be checked before any Visit row exists (e.g. the request fails
     * validation, or fails for a reason unrelated to booking creation).
     */
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key', 128);
            $table->string('endpoint', 255);
            $table->foreignId('clinic_id')->constrained('clinics')->cascadeOnDelete()->cascadeOnUpdate();
            $table->string('actor_type', 20);
            $table->unsignedBigInteger('actor_id');
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('response_status');
            $table->json('response_body');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at');

            $table->unique(
                ['key', 'endpoint', 'clinic_id', 'actor_type', 'actor_id'],
                'idem_scope_uq'
            );
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};

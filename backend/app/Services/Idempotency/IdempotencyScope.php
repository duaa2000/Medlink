<?php

namespace App\Services\Idempotency;

/**
 * Scheduling Spec §17 — what makes two requests "the same key".
 *
 * Endpoint + clinic + actor. The same key under a different endpoint, clinic,
 * or actor is a different key, so all four travel together rather than being
 * passed around as loose arguments that a caller could mismatch.
 */
final class IdempotencyScope
{
    public function __construct(
        public readonly string $key,
        public readonly string $endpoint,
        public readonly int $clinicId,
        public readonly string $actorType,
        public readonly int $actorId,
    ) {}
}

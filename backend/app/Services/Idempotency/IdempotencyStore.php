<?php

namespace App\Services\Idempotency;

use App\Models\IdempotencyKey;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Scheduling Spec §17 — stores and replays request results.
 *
 * Holds the mechanics only. Whether an endpoint *requires* a key, and which
 * clinic scopes it, are decisions belonging to the endpoint and to
 * `IdempotencyScope`; this class just answers "have I seen this exact request
 * before, and what did I answer?"
 */
class IdempotencyStore
{
    /** Spec §17 — the approved retention window. */
    public const RETENTION_HOURS = 24;

    public function find(IdempotencyScope $scope): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('key', $scope->key)
            ->where('endpoint', $scope->endpoint)
            ->where('clinic_id', $scope->clinicId)
            ->where('actor_type', $scope->actorType)
            ->where('actor_id', $scope->actorId)
            ->first();
    }

    /**
     * A stable fingerprint of the request body, so a retry can be told apart
     * from a different request reusing the key.
     *
     * Keys are sorted recursively before hashing: JSON object order is not
     * meaningful, and a client that serialises the same booking with its fields
     * in a different order is retrying, not sending something new.
     *
     * @param  array<string, mixed>  $payload
     */
    public function hash(array $payload): string
    {
        $this->sortRecursively($payload);

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * Record a successful result against its key.
     *
     * A concurrent request that won the race will already have inserted the row,
     * and the unique index rejects the second write. That is a replay rather
     * than an error, so the existing row is returned instead of the exception
     * propagating — two simultaneous retries of one booking must both see the
     * same outcome.
     *
     * @param  array<string, mixed>  $responseBody
     */
    public function remember(
        IdempotencyScope $scope,
        string $requestHash,
        int $responseStatus,
        array $responseBody,
    ): IdempotencyKey {
        try {
            return IdempotencyKey::query()->create([
                'key' => $scope->key,
                'endpoint' => $scope->endpoint,
                'clinic_id' => $scope->clinicId,
                'actor_type' => $scope->actorType,
                'actor_id' => $scope->actorId,
                'request_hash' => $requestHash,
                'response_status' => $responseStatus,
                'response_body' => $responseBody,
                'expires_at' => now()->addHours(self::RETENTION_HOURS),
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->find($scope) ?? throw new \RuntimeException(
                'Idempotency row vanished between insert conflict and re-read.'
            );
        }
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function sortRecursively(array &$payload): void
    {
        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->sortRecursively($value);
            }
        }
        unset($value);

        ksort($payload);
    }
}

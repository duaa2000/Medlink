<?php

namespace App\Http\Middleware;

use App\Exceptions\Booking\IdempotencyKeyConflictException;
use App\Services\Idempotency\IdempotencyScopeResolver;
use App\Services\Idempotency\IdempotencyStore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Scheduling Spec §17 — makes a write replay-safe.
 *
 * A mobile client that times out mid-booking cannot tell whether the booking
 * was created. Without this it would either retry and double-book, or not retry
 * and lose the appointment. With it, retrying the same key returns the original
 * result.
 *
 * **The header is optional here.** A request without one passes straight
 * through, because requiring it is an endpoint's decision, not this
 * middleware's: booking creation requires a key, while Start Session is
 * idempotent as a state transition in its own right and works safely without
 * one (§7.6). Enforcing it centrally would impose the stricter rule everywhere.
 *
 * **Only successful results are stored.** A failed request leaves no row, so the
 * client is free to retry the same key — which is the case §17 explicitly calls
 * out. Storing failures would strand a client on a transient error forever.
 *
 * A replayed response carries the same content as the original, though not
 * necessarily the same JSON key order: MySQL normalises object key order when
 * it stores a JSON document. §17 promises the original *result*, and key order
 * is not part of one — clients read by key, never by position.
 *
 * This composes with transactional safety rather than replacing it (§17):
 * locking stops two *different* requests corrupting state, and this stops one
 * *repeated* request acting twice.
 */
class EnsureIdempotentRequest
{
    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly IdempotencyScopeResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        if ($key === '') {
            return $next($request);
        }

        $scope = $this->resolver->resolve($request, $key);
        $requestHash = $this->store->hash($request->all());

        $existing = $this->store->find($scope);

        if ($existing !== null) {
            if ($existing->request_hash !== $requestHash) {
                throw IdempotencyKeyConflictException::forKey($key);
            }

            return new JsonResponse($existing->response_body, $existing->response_status);
        }

        $response = $next($request);

        if ($this->isStorable($response)) {
            $this->store->remember(
                $scope,
                $requestHash,
                $response->getStatusCode(),
                $this->decode($response),
            );
        }

        return $response;
    }

    /**
     * Successful JSON responses only. A non-JSON response has no body this can
     * faithfully replay, and storing one would return something the client
     * could not parse on retry.
     */
    private function isStorable(Response $response): bool
    {
        return $response instanceof JsonResponse
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}

<?php

namespace App\Services\Idempotency;

use App\Enums\IdempotencyActor;
use App\Models\Clinic;
use App\Models\SessionVisit;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Works out the clinic and actor a key is scoped to (Spec §17).
 *
 * The actor is whoever is authenticated. The clinic is deliberately *not*
 * assumed to be the actor's: a patient belongs to no clinic, so for them it is
 * the clinic the request is about. Getting this wrong would let one key collide
 * across two clinics, which is precisely what the scope rule forbids.
 *
 * Resolution is a documented chain, tried in order, and it **throws rather than
 * guessing** when none applies. A future endpoint that cannot be scoped fails
 * loudly at the first request instead of silently sharing a key space.
 */
class IdempotencyScopeResolver
{
    public function resolve(Request $request, string $key): IdempotencyScope
    {
        $user = $request->user();

        if ($user === null) {
            throw new RuntimeException('Idempotency requires an authenticated actor (Spec §17).');
        }

        return new IdempotencyScope(
            key: $key,
            // The route's action rather than its URI: two paths that resolve to
            // the same action are the same endpoint, and a path carrying an id
            // would otherwise split one endpoint into many key spaces.
            endpoint: $request->route()?->getActionName() ?? $request->path(),
            clinicId: $this->clinicIdFor($request, $user),
            actorType: IdempotencyActor::fromUser($user)->value,
            actorId: (int) $user->getAuthIdentifier(),
        );
    }

    private function clinicIdFor(Request $request, object $user): int
    {
        // 1. A clinic bound directly into the route.
        $routeClinic = $request->route('clinic');
        if ($routeClinic instanceof Clinic) {
            return (int) $routeClinic->id;
        }

        // 2. A session bound into the route carries its clinic.
        $routeSession = $request->route('sessionVisit');
        if ($routeSession instanceof SessionVisit) {
            return (int) $routeSession->clinic_id;
        }

        // 3. Staff belong to exactly one clinic, so theirs scopes the key.
        if (isset($user->clinic_id) && $user->clinic_id !== null) {
            return (int) $user->clinic_id;
        }

        // 4. A patient naming the session they are booking into.
        $sessionId = $request->input('session_visit_id');
        if ($sessionId !== null) {
            $clinicId = SessionVisit::query()->whereKey($sessionId)->value('clinic_id');

            if ($clinicId !== null) {
                return (int) $clinicId;
            }
        }

        throw new RuntimeException(
            'Cannot scope an idempotency key to a clinic for this request. Spec §17 scopes a key '
            .'to endpoint + clinic + actor, so an endpoint that cannot name its clinic must not '
            .'use the idempotency middleware until it can.'
        );
    }
}

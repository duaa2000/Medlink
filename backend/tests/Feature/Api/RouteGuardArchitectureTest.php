<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Architecture guard: stops the cross-role token leak from reappearing.
 *
 * Walking the compiled route table is cheap and catches the mistake at its
 * source — a new route copied from an old one — rather than waiting for a
 * behavioural test to notice that the wrong principal was admitted.
 *
 * No database access, so this runs without the compose stack.
 */
class RouteGuardArchitectureTest extends TestCase
{
    /**
     * Routes that are public by design.
     *
     * @var list<string>
     */
    private const PUBLIC_API_ROUTES = [
        // Legacy auth entry points.
        'api/auth/refresh',
        'api/patient/auth/request-otp',
        'api/patient/auth/verify-otp',
        'api/staff/auth/login',

        // v1 discovery. Public by design: a patient browses doctors and clinics
        // before they have any reason to sign in.
        'api/v1/governorates',
        'api/v1/specializations',
        'api/v1/doctors',
        'api/v1/doctors/{doctor}',

        // SSE stream endpoints (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §4).
        // Deliberately outside auth:patient/auth:staff: browser EventSource
        // cannot send an Authorization header, so each authenticates via a
        // single-use ticket in the query string instead, minted only from an
        // already-authenticated request (POST .../events/ticket, which does
        // carry the normal guard) and validated inside the controller itself.
        'api/v1/patient/events',
        'api/v1/staff/events',
    ];

    /**
     * @return list<RouteDefinition>
     */
    private function apiRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => str_starts_with($route->uri(), 'api/'))
            ->values()
            ->all();
    }

    public function test_no_api_route_uses_the_permissive_sanctum_guard(): void
    {
        foreach ($this->apiRoutes() as $route) {
            $this->assertNotContains(
                'auth:sanctum',
                $route->gatherMiddleware(),
                "Route [{$route->uri()}] uses auth:sanctum, which accepts a token from any "
                .'tokenable model. Use auth:patient or auth:staff instead.'
            );
        }
    }

    public function test_every_protected_api_route_names_a_role_scoped_guard(): void
    {
        $accepted = ['auth:patient', 'auth:staff', 'auth:patient,staff'];

        foreach ($this->apiRoutes() as $route) {
            if (in_array($route->uri(), self::PUBLIC_API_ROUTES, true)) {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $hasRoleScopedGuard = (bool) array_intersect($accepted, $middleware);

            $this->assertTrue(
                $hasRoleScopedGuard,
                "Route [{$route->uri()}] is not in the public allowlist but carries no "
                .'role-scoped auth guard. Add one, or add the route to PUBLIC_API_ROUTES '
                .'if it is genuinely public.'
            );
        }
    }

    public function test_the_expected_guard_is_attached_to_each_protected_route(): void
    {
        $expected = [
            'api/patient/me' => 'auth:patient',
            'api/staff/me' => 'auth:staff',
            'api/user' => 'auth:patient,staff',
            'api/auth/logout' => 'auth:patient,staff',
        ];

        foreach ($expected as $uri => $guard) {
            $route = collect($this->apiRoutes())->firstWhere(fn (RouteDefinition $r) => $r->uri() === $uri);

            $this->assertNotNull($route, "Expected route [{$uri}] to exist.");
            $this->assertContains($guard, $route->gatherMiddleware(), "Route [{$uri}] should use [{$guard}].");
        }
    }

    public function test_login_and_refresh_endpoints_keep_their_throttles(): void
    {
        $expected = [
            'api/auth/refresh' => 'throttle:10,1',
            'api/staff/auth/login' => 'throttle:5,1',
        ];

        foreach ($expected as $uri => $throttle) {
            $route = collect($this->apiRoutes())->firstWhere(fn (RouteDefinition $r) => $r->uri() === $uri);

            $this->assertNotNull($route, "Expected route [{$uri}] to exist.");
            $this->assertContains($throttle, $route->gatherMiddleware(), "Route [{$uri}] lost [{$throttle}].");
        }
    }

    public function test_api_routes_use_controllers_so_the_route_cache_still_works(): void
    {
        // A single closure route disables route:cache for the entire application.
        foreach ($this->apiRoutes() as $route) {
            $this->assertIsString(
                $route->getActionName(),
                "Route [{$route->uri()}] must point at a controller, not a closure."
            );
            $this->assertNotSame(
                'Closure',
                $route->getActionName(),
                "Route [{$route->uri()}] is a closure, which breaks route:cache."
            );
        }
    }

    /**
     * Retired as a guard, kept as a record. Postponement was absent while its
     * contract was unwritten; STAFF_API_DOCS.md §7.7 now specifies it, so the
     * route exists and the guard would be asserting the opposite of the truth.
     *
     * What replaced the guard is narrower and still real: the same-day half is
     * refused at the domain layer because Spec §11a.1 and §12.4 contradict each
     * other — see PostponementTest::test_same_day_postponement_is_refused_as_unspecified().
     */
    public function test_the_postpone_route_is_contracted_and_present(): void
    {
        $uris = array_map(fn ($route) => $route->uri(), $this->apiRoutes());

        $this->assertNotEmpty(
            array_filter($uris, fn (string $uri) => str_contains($uri, 'postpone')),
            'Postponement is contracted in STAFF_API_DOCS.md §7.7 and should be routed.'
        );
    }

    /**
     * Every booking-creation route must carry the idempotency middleware. A
     * client that times out mid-booking cannot tell whether the booking landed,
     * so a creation endpoint without it invites duplicates — and that is far
     * easier to miss when adding a route than to notice afterwards.
     */
    public function test_every_booking_creation_route_is_idempotent(): void
    {
        foreach ($this->apiRoutes() as $route) {
            if ($route->methods()[0] !== 'POST' || ! str_ends_with($route->uri(), '/visits')) {
                continue;
            }

            $this->assertContains(
                'idempotent',
                $route->gatherMiddleware(),
                "Booking route [{$route->uri()}] must carry the idempotent middleware (Spec §17)."
            );
        }
    }
}

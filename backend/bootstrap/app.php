<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\EnsureIdempotentRequest;
use App\Http\Middleware\EnsureVerifiedPatient;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    // Every listener in this app is registered explicitly in
    // AppServiceProvider (see its own doc comments: "registered explicitly
    // ... rather than relying on listener auto-discovery"). Application::
    // configure() calls withEvents() with discovery ON by default before
    // this file runs, so without this override Laravel's auto-discovery
    // silently re-registers every class under app/Listeners a second time
    // (visible via `php artisan event:list`, each listener shown twice —
    // once by class name, once as "Class@handle"). That fired every
    // listener twice per event: two SSE publishes per state change
    // (tests/Feature/Realtime/PublishListenerPayloadTest.php), and would
    // fire every notification listener twice too, were it not for
    // NotificationDispatcher's dedupe ledger absorbing the duplicate.
    ->withEvents(discover: false)
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Caddy terminates TLS on the deploy host and forwards to nginx over
        // plain HTTP, so without this the request looks insecure to Laravel and
        // every asset() emits http:// on an https:// page. The browser then
        // blocks those stylesheets and scripts as mixed content and the site
        // renders unstyled.
        //
        // Scoped to the RFC 1918 ranges rather than '*': the app container
        // publishes no port (deploy/compose.production.yaml) and nginx reaches
        // php-fpm only over the internal bridge network, so a forwarding header
        // can never arrive from a public address. X-Forwarded-Host is
        // deliberately not trusted — Caddy preserves the original Host header,
        // so trusting it would only add a host-header injection vector.
        //
        // Local development is unaffected: docker/nginx/default.conf sends no
        // X-Forwarded-* header at all, and with none present Laravel falls back
        // to the request's real scheme.
        $middleware->trustProxies(
            at: ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Alias only. No global or group middleware is registered, so no existing
        // request path changes behaviour.
        $middleware->alias([
            'patient.verified' => EnsureVerifiedPatient::class,
            'idempotent' => EnsureIdempotentRequest::class,
        ]);

        // Laravel's Authenticate middleware sends every unauthenticated visitor
        // to the route named `login`, which is the *patient* one. A clinic
        // employee whose session expired would land on a patient OTP form,
        // with no way to reach their own sign-in — so the staff area names its
        // own destination.
        //
        // The `login` branch restates the framework's own default rather than
        // returning null to fall back to it: a null here is taken as "no
        // redirect exists", which turns an ordinary guest visit to
        // /patient/dashboard into a bare 401 instead of a redirect.
        //
        // JSON requests never reach this callback, so /api/* and the two
        // */api/* groups keep returning 401 as before.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('staff', 'staff/*')
            ? route('staff.login')
            : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->is('patient/api/*')
                || $request->is('staff/api/*'),
        );

        // Envelope errors for the versioned API, and for the two session-
        // authenticated groups that re-mount the same Api\V1 controllers for the
        // Blade web UIs — patient/api/* (routes/web/patient-api.php) and
        // staff/api/* (routes/web/staff-api.php). Those controllers and the
        // Services/exceptions they throw are shared byte-for-byte with the
        // Sanctum API, so their error shape must match here too — a browser
        // branching on errors.code must not receive an HTML redirect instead.
        // Returning null falls through to Laravel's default handling, so the
        // eight pre-existing /api/* auth endpoints keep their stock payloads
        // byte-identical.
        //
        // The check is on the URL prefix rather than a route marker because
        // route-model-binding 404s are thrown by SubstituteBindings — a group
        // middleware that runs before any route-level middleware could set one.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/v1/*')
                && ! $request->is('patient/api/*')
                && ! $request->is('staff/api/*')) {
                return null;
            }

            return app(ApiExceptionRenderer::class)->render($e, $request);
        });
    })->create();

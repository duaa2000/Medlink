<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\EnsureIdempotentRequest;
use App\Http\Middleware\EnsureVerifiedPatient;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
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
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Envelope errors for the versioned API only. Returning null falls through
        // to Laravel's default handling, so the eight pre-existing /api/* auth
        // endpoints keep their stock payloads byte-identical.
        //
        // The check is on the URL prefix rather than a route marker because
        // route-model-binding 404s are thrown by SubstituteBindings — a group
        // middleware that runs before any route-level middleware could set one.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return app(ApiExceptionRenderer::class)->render($e, $request);
        });
    })->create();

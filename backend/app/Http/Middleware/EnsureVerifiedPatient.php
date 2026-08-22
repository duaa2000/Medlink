<?php

namespace App\Http\Middleware;

use App\Exceptions\Auth\PhoneNotVerifiedException;
use App\Models\Patient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects an authenticated patient whose phone is not verified.
 *
 * Tokens are only issued after OTP verification today, so this is defence in
 * depth rather than the primary control: it stops a token that outlives a
 * verification reset (an admin clearing phone_verified_at, a data correction)
 * from reaching booking-adjacent endpoints.
 *
 * The principal-type check is not redundant with `auth:patient`. This middleware
 * must fail closed if it is ever mounted on a group whose guard resolves a
 * different model, rather than calling isVerified() on something that has no
 * such concept.
 */
class EnsureVerifiedPatient
{
    public function handle(Request $request, Closure $next): Response
    {
        $principal = $request->user();

        if (! $principal instanceof Patient || ! $principal->isVerified()) {
            throw PhoneNotVerifiedException::make();
        }

        return $next($request);
    }
}

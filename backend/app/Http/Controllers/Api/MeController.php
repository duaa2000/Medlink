<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Returns the principal authenticated by the route's guard.
 *
 * Serves the three legacy endpoints GET /api/user, GET /api/patient/me and
 * GET /api/staff/me. Which model comes back is decided entirely by the guard on
 * the route, so this controller makes no role decision of its own.
 *
 * It replaces three route closures. Closures cannot be serialized, so their
 * presence silently disabled `route:cache` for the whole application.
 *
 * The raw model is returned on purpose — NOT an API Resource. These endpoints
 * predate the /api/v1 envelope and their flat payloads are a published contract
 * (docs/API_patient _login_Documentation.md, docs/API_staff_clinic_login_DOCS).
 * Wrapping them would break existing Flutter builds. New code should use the
 * enveloped /api/v1 equivalents instead.
 */
class MeController extends Controller
{
    public function __invoke(Request $request): Model
    {
        /** @var Model $principal Guaranteed non-null by the route's auth middleware. */
        $principal = $request->user();

        return $principal;
    }
}

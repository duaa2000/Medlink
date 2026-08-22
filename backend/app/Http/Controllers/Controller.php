<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    /**
     * Gives controllers $this->authorize(). Laravel 11+ ships this base class
     * empty, so the trait has to be opted into.
     *
     * Only authorization is added here — no response helpers. The legacy auth
     * controllers extend this same class and must keep their flat payloads, so
     * anything that made enveloping accidental would be a hazard.
     */
    use AuthorizesRequests;
}

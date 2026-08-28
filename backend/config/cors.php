<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    | Added because this file did not exist yet, so `HandleCors` fell back to
    | an empty `paths` list and never attached CORS headers to `/api/*`
    | responses — Flutter Web (running on its own dev-server origin) was
    | blocked by the browser before the request reached this app at all,
    | surfacing to the client as a generic network/connection failure.
    |
    | `supports_credentials` stays false: this API authenticates via a
    | `Authorization: Bearer` header (Sanctum personal access tokens), not
    | cookies, so there is no CSRF/credentialed-cookie exposure from
    | allowing any origin here.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];

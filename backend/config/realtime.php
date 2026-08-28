<?php

// Values pinned by the approved SSE contracts — PATIENT_SSE_DOCS.md and
// STAFF_SSE_DOCS.md §4/§9 — and configurable only for local/staging tuning,
// never to change the documented behaviour in production.
return [

    // §4: a ticket authenticates exactly one connection attempt and is
    // deleted the instant it is read.
    'ticket_ttl_seconds' => (int) env('SSE_TICKET_TTL_SECONDS', 60),

    // §9: keeps the connection alive through intermediate proxies.
    'heartbeat_seconds' => (int) env('SSE_HEARTBEAT_SECONDS', 15),

    // §9: the server closes the stream after this long regardless of
    // activity; the client is expected to reconnect with a new ticket.
    'max_stream_lifetime_seconds' => (int) env('SSE_MAX_STREAM_LIFETIME_SECONDS', 120),

    // The Redis connection (config/database.php `redis.*`) used for both
    // publishing (App\Listeners\Realtime) and subscribing (App\Services\Realtime\SseStream).
    'redis_connection' => env('SSE_REDIS_CONNECTION', 'default'),

];

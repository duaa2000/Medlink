<?php

namespace App\Services\Realtime;

use Illuminate\Support\Facades\Redis;

/**
 * The only place that publishes an SSE event onto Redis.
 *
 * Listeners depend on this rather than the Redis facade directly, so a test
 * can mock one seam and assert what was published without a live connection,
 * and so the connection name (config/realtime.php) is resolved in one place.
 */
class RealtimePublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $channel, array $payload): void
    {
        Redis::connection((string) config('realtime.redis_connection'))
            ->publish($channel, json_encode($payload, JSON_THROW_ON_ERROR));
    }
}

<?php

namespace App\Services\Realtime;

use Illuminate\Support\Facades\Redis;
use Redis as PhpRedis;
use RedisException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams one Redis pub/sub channel to the client as Server-Sent Events
 * (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §9).
 *
 * phpredis's `subscribe()` blocks until a message arrives or the underlying
 * socket's read timeout elapses — plain PHP has no listener-and-timer
 * primitive to interleave the two, so the read timeout *is* the heartbeat
 * clock: every `heartbeat_seconds` with no message, phpredis throws a
 * `RedisException`, we send `: hb` and re-subscribe, until
 * `max_stream_lifetime_seconds` is reached and the connection closes cleanly.
 * The client is expected to reconnect with a freshly minted ticket (§9) —
 * this is routine, not a failure.
 *
 * phpredis leaves the socket unusable after that read-timeout exception —
 * every subsequent subscribe() on the same client returns immediately
 * instead of blocking again, spinning the loop hundreds of times a second
 * instead of once per heartbeat. Redis::purge() + a fresh connection() after
 * each heartbeat is the only way to get a socket that still honours the read
 * timeout (verified manually: without it, iteration 2 onward never blocks).
 *
 * Full timing/heartbeat behaviour is verified manually (curl -N against a
 * ticketed URL), not by an automated test: a PHPUnit run cannot open a real
 * long-lived streamed HTTP connection and observe wall-clock heartbeat
 * cadence without itself blocking for the stream's lifetime.
 */
class SseStream
{
    public function respond(string $channel): StreamedResponse
    {
        $heartbeatSeconds = (int) config('realtime.heartbeat_seconds');
        $maxLifetimeSeconds = (int) config('realtime.max_stream_lifetime_seconds');
        $connection = (string) config('realtime.redis_connection');

        $response = new StreamedResponse(
            fn () => $this->run($channel, $heartbeatSeconds, $maxLifetimeSeconds, $connection)
        );

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('Connection', 'keep-alive');
        // nginx must not buffer this response, or nothing reaches the client
        // until the connection closes — see the deploy note in both SSE docs.
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function run(string $channel, int $heartbeatSeconds, int $maxLifetimeSeconds, string $connection): void
    {
        // PHP-FPM's default max_execution_time (typically 30s) applies to
        // this request like any other — nothing about a StreamedResponse
        // callback exempts it. Without this, php-fpm kills the process with
        // a FatalError well before max_stream_lifetime_seconds is reached,
        // however the loop below is timed. The loop itself remains the only
        // thing that decides when the stream ends (§9) — this just stops the
        // runtime from ending it first.
        set_time_limit(0);
        ignore_user_abort(true);

        // Strip every buffering level (framework- and php.ini-level alike),
        // not just flush one — a stray level left in place holds heartbeats
        // and events in memory instead of putting them on the wire, which
        // looks identical to a hang from the client's side.
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        ob_implicit_flush(true);

        $deadline = microtime(true) + $maxLifetimeSeconds;

        $client = $this->freshClient($connection, $heartbeatSeconds);

        while (microtime(true) < $deadline && ! connection_aborted()) {
            try {
                $client->subscribe([$channel], function ($redis, $chan, $message): void {
                    echo 'data: '.$message."\n\n";
                    $this->flush();

                    // See SseStreamTick: this is the documented way back out
                    // of subscribe()'s internal loop after one message.
                    throw new SseStreamTick;
                });
            } catch (SseStreamTick) {
                continue;
            } catch (RedisException $e) {
                if (! str_contains(strtolower($e->getMessage()), 'read error')) {
                    throw $e;
                }

                echo ": hb\n\n";
                $this->flush();

                // The socket that just timed out won't block on a future
                // read no matter how many times we resubscribe on it — see
                // the class docblock. A fresh connection is the only fix.
                $client = $this->freshClient($connection, $heartbeatSeconds);
            }
        }
    }

    private function freshClient(string $connection, int $heartbeatSeconds): PhpRedis
    {
        Redis::purge($connection);

        /** @var PhpRedis $client */
        $client = Redis::connection($connection)->client();
        $client->setOption(PhpRedis::OPT_READ_TIMEOUT, $heartbeatSeconds);

        return $client;
    }

    private function flush(): void
    {
        // run() strips every buffering level up front, so there is normally
        // nothing to ob_flush() — only call it if something (e.g. a warning
        // handler) has since opened one, and never let a "no buffer to
        // flush" notice surface.
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }
}

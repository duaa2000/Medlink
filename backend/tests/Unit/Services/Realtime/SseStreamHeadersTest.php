<?php

namespace Tests\Unit\Services\Realtime;

use App\Services\Realtime\SseStream;
use Tests\TestCase;

/**
 * Only the response's headers — never invokes the streaming callback, which
 * would open a real Redis connection and block for up to
 * config('realtime.max_stream_lifetime_seconds'). Heartbeat cadence and the
 * max-lifetime cutoff are verified manually (curl -N against a ticketed URL)
 * per the "manual checklist" in both SSE docs.
 */
class SseStreamHeadersTest extends TestCase
{
    public function test_respond_sets_the_documented_sse_headers(): void
    {
        $response = (new SseStream)->respond('some-channel');

        $this->assertSame('text/event-stream', $response->headers->get('Content-Type'));
        // Symfony's ResponseHeaderBag computes Cache-Control from its own
        // directive set and appends `private` whenever `public` isn't
        // present — harmless here (a stream is never cached either way) and
        // not something this class controls.
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        $this->assertSame('keep-alive', $response->headers->get('Connection'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
    }
}

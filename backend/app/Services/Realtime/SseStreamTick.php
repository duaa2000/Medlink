<?php

namespace App\Services\Realtime;

use RuntimeException;

/**
 * Internal control-flow signal used only by SseStream.
 *
 * phpredis's `subscribe()` calls its callback for every message and does not
 * return control on its own — the documented way out, so the stream's
 * deadline and connection state can be re-checked between messages, is to
 * throw from inside the callback. Never thrown or caught outside SseStream.
 */
final class SseStreamTick extends RuntimeException {}

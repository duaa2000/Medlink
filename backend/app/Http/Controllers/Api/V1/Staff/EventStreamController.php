<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Exceptions\Realtime\InvalidTicketException;
use App\Http\Controllers\Controller;
use App\Services\Realtime\RealtimeChannel;
use App\Services\Realtime\SseStream;
use App\Services\Realtime\SseTicketService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The SSE stream endpoint itself. Deliberately outside `auth:staff` — see
 * routes/api/v1/staff-events.php — since EventSource cannot send an
 * Authorization header; the query-string ticket (§5.1) is the only
 * credential this accepts (STAFF_SSE_DOCS.md §4/§5.2).
 */
class EventStreamController extends Controller
{
    public function __construct(
        private readonly SseTicketService $tickets,
        private readonly SseStream $stream,
    ) {}

    public function stream(Request $request): StreamedResponse
    {
        $claim = $this->tickets->consume($request->query('ticket'));

        if ($claim['role'] !== 'staff' || ! isset($claim['clinic_id'])) {
            throw InvalidTicketException::make();
        }

        return $this->stream->respond(RealtimeChannel::staffClinic((int) $claim['clinic_id']));
    }
}

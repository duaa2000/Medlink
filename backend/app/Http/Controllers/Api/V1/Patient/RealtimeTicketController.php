<?php

namespace App\Http\Controllers\Api\V1\Patient;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Realtime\SseTicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RealtimeTicketController extends Controller
{
    public function __construct(private readonly SseTicketService $tickets) {}

    /**
     * Mints a single-use, 60-second ticket that authenticates the SSE stream
     * connection in place of the bearer token EventSource cannot send
     * (PATIENT_SSE_DOCS.md §5.1).
     */
    public function store(Request $request): JsonResponse
    {
        $ticket = $this->tickets->issueForPatient((int) $request->user()->id);

        return ApiResponse::success($ticket);
    }
}

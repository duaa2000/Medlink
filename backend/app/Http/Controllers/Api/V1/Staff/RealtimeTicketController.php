<?php

namespace App\Http\Controllers\Api\V1\Staff;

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
     * (STAFF_SSE_DOCS.md §5.1).
     *
     * `clinic_id` is read from the authenticated ClinicStaff, never from the
     * request — the ticket is what scopes the later stream to this staff
     * member's own clinic (§4, §6).
     */
    public function store(Request $request): JsonResponse
    {
        $staff = $request->user();

        $ticket = $this->tickets->issueForStaff((int) $staff->id, (int) $staff->clinic_id);

        return ApiResponse::success($ticket);
    }
}

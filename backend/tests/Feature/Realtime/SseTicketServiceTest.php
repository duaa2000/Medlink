<?php

namespace Tests\Feature\Realtime;

use App\Exceptions\Realtime\InvalidTicketException;
use App\Services\Realtime\SseTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SseTicketService in isolation — PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §5.2:
 * one error, one code, for every way a ticket can fail to validate.
 */
class SseTicketServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_for_patient_round_trips_through_consume(): void
    {
        $ticket = app(SseTicketService::class)->issueForPatient(7);

        $claim = app(SseTicketService::class)->consume($ticket['ticket']);

        $this->assertSame(['role' => 'patient', 'id' => 7], $claim);
    }

    public function test_issue_for_staff_round_trips_including_clinic_id(): void
    {
        $ticket = app(SseTicketService::class)->issueForStaff(3, 12);

        $claim = app(SseTicketService::class)->consume($ticket['ticket']);

        $this->assertSame(['role' => 'staff', 'id' => 3, 'clinic_id' => 12], $claim);
    }

    public function test_consume_rejects_a_null_ticket(): void
    {
        $this->expectException(InvalidTicketException::class);

        app(SseTicketService::class)->consume(null);
    }

    public function test_consume_rejects_an_empty_ticket(): void
    {
        $this->expectException(InvalidTicketException::class);

        app(SseTicketService::class)->consume('');
    }

    public function test_consume_rejects_an_unknown_ticket(): void
    {
        $this->expectException(InvalidTicketException::class);

        app(SseTicketService::class)->consume('never-issued');
    }

    public function test_consume_is_destructive_even_when_the_caller_never_uses_the_result(): void
    {
        $ticket = app(SseTicketService::class)->issueForPatient(7)['ticket'];

        app(SseTicketService::class)->consume($ticket);

        $this->expectException(InvalidTicketException::class);
        app(SseTicketService::class)->consume($ticket);
    }
}

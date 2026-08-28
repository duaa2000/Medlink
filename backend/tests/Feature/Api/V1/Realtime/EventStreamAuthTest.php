<?php

namespace Tests\Feature\Api\V1\Realtime;

use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Services\Realtime\SseTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §4/§5.2/§6 — authorization for the
 * stream endpoint itself.
 *
 * Every case here fails ticket validation before SseStream ever opens a
 * Redis connection, so these stay fast and deterministic — no real streaming
 * is exercised (see tests/Unit/Services/Realtime/SseStreamHeadersTest.php and
 * the "manual checklist" in both SSE docs for that).
 */
class EventStreamAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_stream_rejects_a_missing_ticket(): void
    {
        $this->getJson('/api/v1/patient/events')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    public function test_staff_stream_rejects_a_missing_ticket(): void
    {
        $this->getJson('/api/v1/staff/events')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    public function test_patient_stream_rejects_an_unknown_ticket(): void
    {
        $this->getJson('/api/v1/patient/events?ticket=does-not-exist')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    /**
     * A ticket minted for the patient stream must not open the staff stream,
     * and vice versa — the ticket's role is checked, not just its validity.
     */
    public function test_a_patient_ticket_cannot_open_the_staff_stream(): void
    {
        $patient = Patient::factory()->create();
        $ticket = app(SseTicketService::class)->issueForPatient($patient->id)['ticket'];

        $this->getJson('/api/v1/staff/events?ticket='.$ticket)
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    public function test_a_staff_ticket_cannot_open_the_patient_stream(): void
    {
        $staff = ClinicStaff::factory()->create();
        $ticket = app(SseTicketService::class)->issueForStaff($staff->id, $staff->clinic_id)['ticket'];

        $this->getJson('/api/v1/patient/events?ticket='.$ticket)
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    /**
     * A ticket rejected by role-mismatch above is still consumed on that
     * first (failed) attempt — Cache::pull() reads and deletes in the same
     * call, before the role check runs — so it cannot be replayed either.
     */
    public function test_a_rejected_ticket_cannot_be_retried(): void
    {
        $staff = ClinicStaff::factory()->create();
        $ticket = app(SseTicketService::class)->issueForStaff($staff->id, $staff->clinic_id)['ticket'];

        $this->getJson('/api/v1/patient/events?ticket='.$ticket)->assertUnauthorized();
        $this->getJson('/api/v1/staff/events?ticket='.$ticket)
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'INVALID_TICKET');
    }

    /**
     * RouteGuardArchitectureTest allowlists these two URIs; this asserts the
     * concrete reason why — no role-scoped guard middleware at all.
     */
    public function test_stream_routes_carry_no_sanctum_guard(): void
    {
        foreach (['api/v1/patient/events', 'api/v1/staff/events'] as $uri) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri);

            $this->assertNotNull($route, "Expected route [{$uri}] to exist.");
            $this->assertEmpty(
                array_intersect(['auth:patient', 'auth:staff', 'auth:patient,staff', 'auth:sanctum'], $route->gatherMiddleware()),
                "Route [{$uri}] must authenticate via ticket only, not a Sanctum guard."
            );
        }
    }
}

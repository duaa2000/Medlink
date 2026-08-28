<?php

namespace Tests\Feature\Api\V1\Realtime;

use App\Exceptions\Realtime\InvalidTicketException;
use App\Models\ClinicStaff;
use App\Models\Patient;
use App\Services\Auth\ApiTokenService;
use App\Services\Realtime\SseTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §5.1 — the ticket-mint endpoint.
 */
class SseTicketEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsPatient(?Patient $patient = null): Patient
    {
        Auth::forgetGuards();

        $patient ??= Patient::factory()->create();

        $token = app(ApiTokenService::class)
            ->issueFor($patient, 'sse-ticket-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $patient;
    }

    private function actingAsStaff(?ClinicStaff $staff = null): ClinicStaff
    {
        Auth::forgetGuards();

        $staff ??= ClinicStaff::factory()->create();

        $token = app(ApiTokenService::class)
            ->issueFor($staff, 'sse-ticket-test', '127.0.0.1', ['*'])
            ->accessToken;

        $this->withHeader('Authorization', 'Bearer '.$token);

        return $staff;
    }

    public function test_patient_can_mint_a_ticket(): void
    {
        $this->actingAsPatient();

        $response = $this->postJson('/api/v1/patient/events/ticket')->assertOk();

        $response->assertJson(['success' => true])
            ->assertJsonPath('data.expires_in', 60)
            ->assertJsonStructure(['data' => ['ticket', 'expires_in']]);

        $this->assertIsString($response->json('data.ticket'));
        $this->assertNotSame('', $response->json('data.ticket'));
    }

    public function test_staff_can_mint_a_ticket(): void
    {
        $this->actingAsStaff();

        $response = $this->postJson('/api/v1/staff/events/ticket')->assertOk();

        $response->assertJson(['success' => true])
            ->assertJsonPath('data.expires_in', 60)
            ->assertJsonStructure(['data' => ['ticket', 'expires_in']]);
    }

    public function test_unauthenticated_request_cannot_mint_a_patient_ticket(): void
    {
        Auth::forgetGuards();

        $this->postJson('/api/v1/patient/events/ticket')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    public function test_unauthenticated_request_cannot_mint_a_staff_ticket(): void
    {
        Auth::forgetGuards();

        $this->postJson('/api/v1/staff/events/ticket')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', 'UNAUTHENTICATED');
    }

    /**
     * Cross-guard rejection (CLAUDE.md §9 — every protected operation is
     * enforced server-side, never inferred from which token merely parses).
     */
    public function test_a_patient_token_cannot_mint_a_staff_ticket(): void
    {
        $this->actingAsPatient();

        $this->postJson('/api/v1/staff/events/ticket')->assertUnauthorized();
    }

    public function test_a_staff_token_cannot_mint_a_patient_ticket(): void
    {
        $this->actingAsStaff();

        $this->postJson('/api/v1/patient/events/ticket')->assertUnauthorized();
    }

    /**
     * STAFF_SSE_DOCS.md §4/§6 — clinic_id comes only from the authenticated
     * ClinicStaff record, never from client input (there is none to give),
     * and two different staff members never end up sharing a clinic scope.
     */
    public function test_staff_ticket_is_bound_to_the_staff_members_own_clinic(): void
    {
        $staffA = ClinicStaff::factory()->create();
        $staffB = ClinicStaff::factory()->create();

        $this->assertNotSame($staffA->clinic_id, $staffB->clinic_id);

        $this->actingAsStaff($staffA);
        $ticketA = $this->postJson('/api/v1/staff/events/ticket')->assertOk()->json('data.ticket');

        $this->actingAsStaff($staffB);
        $ticketB = $this->postJson('/api/v1/staff/events/ticket')->assertOk()->json('data.ticket');

        $claimA = app(SseTicketService::class)->consume($ticketA);
        $claimB = app(SseTicketService::class)->consume($ticketB);

        $this->assertSame($staffA->clinic_id, $claimA['clinic_id']);
        $this->assertSame($staffB->clinic_id, $claimB['clinic_id']);
    }

    /**
     * The security property PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §4
     * actually requires: a ticket opens exactly one connection.
     */
    public function test_a_ticket_is_consumed_on_first_use_and_rejected_on_a_second(): void
    {
        $this->actingAsPatient();

        $ticket = $this->postJson('/api/v1/patient/events/ticket')->assertOk()->json('data.ticket');

        $claim = app(SseTicketService::class)->consume($ticket);
        $this->assertSame('patient', $claim['role']);

        $this->expectExceptionObject(
            InvalidTicketException::make()
        );

        app(SseTicketService::class)->consume($ticket);
    }

    public function test_ticket_ttl_matches_the_documented_60_seconds(): void
    {
        Cache::spy();

        $this->actingAsPatient();
        $this->postJson('/api/v1/patient/events/ticket')->assertOk();

        Cache::shouldHaveReceived('put')
            ->once()
            ->withArgs(fn (string $key, array $payload, int $ttl) => $ttl === 60 && str_starts_with($key, 'sse-ticket:'));
    }
}

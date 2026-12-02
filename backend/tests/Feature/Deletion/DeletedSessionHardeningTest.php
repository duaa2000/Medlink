<?php

namespace Tests\Feature\Deletion;

use App\Models\Patient;
use App\Models\SessionVisit;
use App\Models\Visit;
use App\Services\Auth\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The patient's appointment list joins `session_visits` directly, and a raw join
 * ignores soft deletes. A deleted session must not leak an appointment through it
 * even when the appointment row itself is still live.
 */
class DeletedSessionHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_appointment_of_a_deleted_session_is_not_listed_to_the_patient(): void
    {
        $patient = Patient::factory()->create();
        $session = SessionVisit::factory()->create();
        Visit::factory()->forSession($session)->forPatient($patient)->create();
        $bearer = app(ApiTokenService::class)->issueFor($patient, 'p', '127.0.0.1', ['*'])->accessToken;

        $this->withToken($bearer)->getJson('/api/v1/patient/visits')->assertOk()->assertJsonCount(1, 'data.items');

        $session->delete();

        $this->withToken($bearer)->getJson('/api/v1/patient/visits')->assertOk()->assertJsonCount(0, 'data.items');
    }
}

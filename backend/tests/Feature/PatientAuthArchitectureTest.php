<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatientAuthArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_api_and_web_guards_are_separate(): void
    {
        $this->assertSame('sanctum', config('auth.guards.patient.driver'));
        $this->assertSame('session', config('auth.guards.patient_web.driver'));
        $this->assertSame('patients', config('auth.guards.patient.provider'));
        $this->assertSame('patients', config('auth.guards.patient_web.provider'));
    }

    public function test_patient_web_login_route_exists(): void
    {
        $response = $this->get('/patient/login');

        $response->assertOk();
    }

    public function test_patient_api_me_route_requires_sanctum(): void
    {
        $this->get('/api/patient/me')->assertUnauthorized();
    }
}

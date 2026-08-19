<?php

namespace Tests\Feature;

use App\Filament\Resources\DoctorResource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DoctorResourceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_create_requires_authenticated_admin_user(): void
    {
        $this->expectException(AuthorizationException::class);

        DoctorResource::authorizeCreate();
    }

    public function test_doctor_create_page_is_accessible_to_authenticated_admin_user(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@medlink.test',
        ]);

        $response = $this->actingAs($user)->get('/admin/doctors/create');

        $response->assertOk();
    }
}

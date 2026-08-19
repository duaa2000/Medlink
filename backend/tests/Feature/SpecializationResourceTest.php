<?php

namespace Tests\Feature;

use App\Filament\Resources\SpecializationResource\Pages\CreateSpecialization;
use App\Filament\Resources\SpecializationResource\Pages\ListSpecializations;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SpecializationResourceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Per the approved System Admin rule: any authenticated `users` record
     * is an Admin, with no additional role/is_admin check.
     */
    public function test_any_authenticated_users_record_can_access_specialization_index(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin/specializations');

        $response->assertOk();
    }

    public function test_any_authenticated_users_record_can_access_specialization_create_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin/specializations/create');

        $response->assertOk();
    }

    public function test_unauthenticated_user_cannot_access_specialization_management(): void
    {
        $response = $this->from('/admin/login')->get('/admin/specializations');

        $response->assertRedirect('/admin/login');
    }

    /**
     * Proves the fillable fix from Stage 2: is_active now actually persists
     * through the real Filament form, not just at the model layer.
     */
    public function test_specialization_can_be_created_through_the_form_with_is_active_persisted(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateSpecialization::class)
            ->fillForm([
                'name' => 'Cardiology',
                'is_active' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('specializations', [
            'name' => 'Cardiology',
            'is_active' => 0,
        ]);
    }

    public function test_specialization_list_shows_related_doctor_count(): void
    {
        $user = User::factory()->create();
        $specialization = Specialization::query()->create(['name' => 'Neurology', 'is_active' => true]);

        Doctor::query()->create([
            'full_name' => 'Dr. Neuro',
            'phone' => '+963900000800',
            'specialization_id' => $specialization->id,
        ]);

        Livewire::actingAs($user)
            ->test(ListSpecializations::class)
            ->assertSee('Neurology')
            ->assertSee('1'); // doctors_count
    }

    public function test_specialization_search_by_name_resolves_correctly(): void
    {
        $orthopedics = Specialization::query()->create(['name' => 'Orthopedics', 'is_active' => true]);
        $pediatrics = Specialization::query()->create(['name' => 'Pediatrics', 'is_active' => true]);
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListSpecializations::class)
            ->searchTable('Orthopedics')
            ->assertCanSeeTableRecords([$orthopedics])
            ->assertCanNotSeeTableRecords([$pediatrics]);
    }

    public function test_inactive_status_filter_resolves_correctly(): void
    {
        $active = Specialization::query()->create(['name' => 'Active Spec', 'is_active' => true]);
        $inactive = Specialization::query()->create(['name' => 'Inactive Spec', 'is_active' => false]);
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListSpecializations::class)
            ->filterTable('is_active', 0)
            ->assertCanSeeTableRecords([$inactive])
            ->assertCanNotSeeTableRecords([$active]);
    }
}

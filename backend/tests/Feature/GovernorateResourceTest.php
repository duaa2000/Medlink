<?php

namespace Tests\Feature;

use App\Filament\Resources\GovernorateResource\Pages\CreateGovernorate;
use App\Filament\Resources\GovernorateResource\Pages\ListGovernorates;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GovernorateResourceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Per the approved System Admin rule: any authenticated `users` record
     * is an Admin, with no additional role/is_admin check.
     */
    public function test_any_authenticated_users_record_can_access_governorate_index(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin/governorates');

        $response->assertOk();
    }

    public function test_any_authenticated_users_record_can_access_governorate_create_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/admin/governorates/create');

        $response->assertOk();
    }

    public function test_unauthenticated_user_cannot_access_governorate_management(): void
    {
        $response = $this->from('/admin/login')->get('/admin/governorates');

        $response->assertRedirect('/admin/login');
    }

    /**
     * Proves the fillable fix from Stage 2: is_active now actually persists
     * through the real Filament form, not just at the model layer.
     */
    public function test_governorate_can_be_created_through_the_form_with_is_active_persisted(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(CreateGovernorate::class)
            ->fillForm([
                'code' => 'DAM',
                'name_ar' => 'دمشق',
                'is_active' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('governorates', [
            'code' => 'DAM',
            'name_ar' => 'دمشق',
            'is_active' => 0,
        ]);
    }

    public function test_governorate_list_shows_related_clinic_count(): void
    {
        $user = User::factory()->create();
        $governorate = Governorate::query()->create(['code' => 'ALP', 'name_ar' => 'حلب', 'is_active' => true]);

        $doctor = Doctor::query()->create([
            'full_name' => 'Dr. Aleppo',
            'phone' => '+963900000900',
        ]);

        Clinic::query()->create([
            'doctor_id' => $doctor->id,
            'governorate_id' => $governorate->id,
            'address_text' => 'Aleppo Clinic',
            'status' => 'active',
        ]);

        Livewire::actingAs($user)
            ->test(ListGovernorates::class)
            ->assertSee('حلب')
            ->assertSee('1'); // clinics_count
    }

    public function test_governorate_search_by_name_resolves_correctly(): void
    {
        $damascus = Governorate::query()->create(['code' => 'DAM2', 'name_ar' => 'دمشق الثانية', 'is_active' => true]);
        $homs = Governorate::query()->create(['code' => 'HMS', 'name_ar' => 'حمص', 'is_active' => true]);
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListGovernorates::class)
            ->searchTable('حمص')
            ->assertCanSeeTableRecords([$homs])
            ->assertCanNotSeeTableRecords([$damascus]);
    }

    public function test_inactive_status_filter_resolves_correctly(): void
    {
        $active = Governorate::query()->create(['code' => 'ACT', 'name_ar' => 'نشط', 'is_active' => true]);
        $inactive = Governorate::query()->create(['code' => 'INA', 'name_ar' => 'غير نشط', 'is_active' => false]);
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListGovernorates::class)
            ->filterTable('is_active', 0)
            ->assertCanSeeTableRecords([$inactive])
            ->assertCanNotSeeTableRecords([$active]);
    }
}

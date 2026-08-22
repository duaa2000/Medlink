<?php

namespace Tests\Feature;

use App\Filament\Resources\GovernorateResource\Pages\CreateGovernorate;
use App\Filament\Resources\GovernorateResource\Pages\ListGovernorates;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\User;
use Database\Factories\GovernorateFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * `governorates.code` and `name_ar` are MySQL ENUM columns restricted to the 14
 * Syrian governorates, and migration 2026_08_18_000013 seeds all 14 rows as
 * reference data. Tests therefore fetch the governorate they need via
 * GovernorateFactory::ensure() instead of inventing codes — an unlisted value
 * raises "Data truncated for column 'code'", and a listed one collides with the
 * unique index on the already-seeded row.
 */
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

        // All 14 governorates are seeded and `code` is unique, so the form can
        // only create one that is currently absent. Remove the seeded row first:
        // what this test proves is that is_active survives the real Filament
        // form, not that a fifteenth governorate can exist.
        Governorate::query()->where('code', 'Damascus')->delete();

        Livewire::actingAs($user)
            ->test(CreateGovernorate::class)
            ->fillForm([
                'code' => 'Damascus',
                'name_ar' => 'دمشق',
                'is_active' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('governorates', [
            'code' => 'Damascus',
            'name_ar' => 'دمشق',
            'is_active' => 0,
        ]);
    }

    public function test_governorate_list_shows_related_clinic_count(): void
    {
        $user = User::factory()->create();
        $governorate = GovernorateFactory::ensure('Aleppo');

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
            // All 14 governorates are seeded, the table paginates at 10, and it
            // sorts by name_ar — so which page 'حلب' lands on depends on the
            // database's Arabic collation. Narrow to the record under test so
            // this asserts the clinics_count column, not row ordering.
            ->searchTable('حلب')
            ->assertCanSeeTableRecords([$governorate])
            ->assertSee('حلب')
            ->assertSee('1'); // clinics_count
    }

    public function test_governorate_search_by_name_resolves_correctly(): void
    {
        $damascus = GovernorateFactory::ensure('Damascus');
        $homs = GovernorateFactory::ensure('Homs');
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListGovernorates::class)
            ->searchTable('حمص')
            ->assertCanSeeTableRecords([$homs])
            ->assertCanNotSeeTableRecords([$damascus]);
    }

    public function test_inactive_status_filter_resolves_correctly(): void
    {
        $active = GovernorateFactory::ensure('Damascus');

        // Seeded governorates are all active, so deactivate a real one rather
        // than inventing a placeholder row.
        $inactive = GovernorateFactory::ensure('Homs');
        $inactive->update(['is_active' => false]);

        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(ListGovernorates::class)
            ->filterTable('is_active', 0)
            ->assertCanSeeTableRecords([$inactive])
            ->assertCanNotSeeTableRecords([$active]);
    }
}

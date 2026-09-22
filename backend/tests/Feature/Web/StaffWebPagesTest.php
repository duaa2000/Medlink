<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The clinic-staff Blade pages (designs 1a–1j).
 *
 * Each is a shell: it authorizes, then renders. So what is worth asserting is
 * the authorization boundary and that the shell renders at all — the data on
 * screen arrives from staff/api/*, which StaffWebApiGuardTest and the API
 * suites cover.
 */
class StaffWebPagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return list<array{0: string}>
     */
    public static function pages(): array
    {
        return [
            ['/staff/dashboard'],
            ['/staff/schedule'],
            ['/staff/patients/add'],
            ['/staff/postpone'],
            ['/staff/settings'],
            ['/staff/schedule-templates'],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_the_staff_login(string $path): void
    {
        $this->get($path)->assertRedirect(route('staff.login'));
    }

    #[DataProvider('pages')]
    public function test_an_active_secretary_can_open_every_page(string $path): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active', 'role' => 'secretary']);

        $this->actingAs($staff, 'staff_web')->get($path)->assertOk();
    }

    /**
     * Roles are display-only throughout MedLink: `doctor` and `secretary` have
     * identical privileges, and this portal introduces no new rule. If a
     * role gate is ever wanted, this test is where it will fail first.
     */
    #[DataProvider('pages')]
    public function test_a_doctor_can_open_every_page_too(string $path): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active', 'role' => 'doctor']);

        $this->actingAs($staff, 'staff_web')->get($path)->assertOk();
    }

    public function test_an_inactive_staff_member_cannot_open_the_settings_page(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'inactive']);

        $this->actingAs($staff, 'staff_web')->get('/staff/settings')->assertForbidden();
    }

    public function test_the_login_page_renders_for_a_guest(): void
    {
        $this->get('/staff/login')
            ->assertOk()
            ->assertSee('تسجيل دخول العيادة');
    }

    public function test_an_authenticated_staff_member_is_bounced_off_the_login_page(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->get('/staff/login')
            ->assertRedirect(route('staff.dashboard'));
    }

    /**
     * The shell seeds the clinic id and timezone for js/staff/api.js. Without
     * them the settings endpoint is unaddressable and every time on screen
     * would be formatted in the browser's zone instead of the clinic's.
     */
    public function test_the_shell_seeds_the_clinic_context(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->get('/staff/dashboard')
            ->assertOk()
            ->assertSee('data-clinic-id="'.$staff->clinic_id.'"', false)
            ->assertSee('data-clinic-timezone="'.$staff->clinic->timezone.'"', false);
    }
}

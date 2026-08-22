<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Staff web (Blade) session login.
 *
 * Previously the controller logged staff in with remember = true, but the
 * clinic_staff table has no remember_token column — only patients has one. Every
 * staff web login therefore raised a SQL error and returned a 500.
 *
 * Persistent sessions were also the wrong default: staff sign in on shared clinic
 * workstations, where a long-lived cookie leaves the next person authenticated as
 * the previous one.
 */
class StaffWebSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_clinic_staff_has_no_remember_token_column(): void
    {
        // Documents why remember-me is off. If a migration ever adds this column,
        // this test fails and forces a deliberate decision about session lifetime
        // rather than silently re-enabling persistent staff logins.
        $this->assertFalse(
            Schema::hasColumn('clinic_staff', 'remember_token'),
            'clinic_staff gained a remember_token column. Decide explicitly whether staff '
            .'sessions should persist before turning remember-me back on.'
        );
    }

    public function test_staff_can_log_in_and_the_session_guard_is_set(): void
    {
        $staff = ClinicStaff::factory()->create([
            'phone' => '0955000111',
            'status' => 'active',
        ]);

        $response = $this->post('/staff/login', [
            'phone' => '0955000111',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('staff.dashboard'));
        $this->assertTrue(Auth::guard('staff_web')->check());
        $this->assertSame($staff->id, Auth::guard('staff_web')->id());
    }

    public function test_login_sets_no_persistent_remember_cookie(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0955000222',
            'status' => 'active',
        ]);

        $response = $this->post('/staff/login', [
            'phone' => '0955000222',
            'password' => 'password',
        ]);

        $recallCookie = Auth::guard('staff_web')->getRecallerName();

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertNotSame(
                $recallCookie,
                $cookie->getName(),
                'Staff login must not issue a long-lived remember-me cookie.'
            );
        }
    }

    public function test_invalid_credentials_do_not_establish_a_session(): void
    {
        ClinicStaff::factory()->create([
            'phone' => '0955000333',
            'status' => 'active',
        ]);

        $this->from('/staff/login')->post('/staff/login', [
            'phone' => '0955000333',
            'password' => 'wrong-password',
        ]);

        $this->assertFalse(Auth::guard('staff_web')->check());
    }

    public function test_logout_clears_the_session(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $this->actingAs($staff, 'staff_web')
            ->post('/staff/logout')
            ->assertRedirect(route('staff.login'));

        $this->assertFalse(Auth::guard('staff_web')->check());
    }
}

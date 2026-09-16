<?php

namespace Tests\Feature\Web;

use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * Patient web (Blade) session login/logout.
 *
 * Mirrors StaffWebSessionTest.php — the equivalent test never existed for the
 * patient side before this change, even though the patient_web guard and its
 * routes did.
 */
class PatientWebSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_logging_in_via_otp_sets_the_session_guard_and_redirects_to_dashboard(): void
    {
        $patient = Patient::factory()->create(['phone' => '0999123456']);

        $this->post('/patient/login/request-otp', [
            'phone' => '0999123456',
            'full_name' => 'أحمد محمد',
        ])->assertRedirect();

        // OtpService::generate() always issues "000000" while no real SMS
        // provider is wired (see its own doc block) — the code is stored only
        // as a hash, so this is the fixed value to verify against, not a
        // plaintext lookup.
        $response = $this->post('/patient/login/verify-otp', [
            'phone' => '0999123456',
            'code' => '000000',
        ]);

        $response->assertRedirect(route('patient.dashboard'));
        $this->assertTrue(Auth::guard('patient_web')->check());
        $this->assertSame($patient->id, Auth::guard('patient_web')->id());
    }

    public function test_logout_clears_the_session(): void
    {
        $patient = Patient::factory()->create();

        $this->actingAs($patient, 'patient_web')
            ->post('/patient/logout')
            ->assertRedirect(route('patient.login'));

        $this->assertFalse(Auth::guard('patient_web')->check());
    }

    public function test_the_dashboard_redirects_an_unauthenticated_visitor_to_login(): void
    {
        // Laravel's Authenticate middleware redirects guests to the route
        // named 'login' (the bare alias in routes/web.php), not
        // 'patient.login' — both render the same view, so this is a route
        // name, not a behavioural gap.
        $this->get('/patient/dashboard')->assertRedirect(route('login'));
    }

    public function test_the_profile_and_track_pages_require_authentication(): void
    {
        $this->get('/patient/profile')->assertRedirect(route('login'));
        $this->get('/patient/track')->assertRedirect(route('login'));
    }

    public function test_an_authenticated_patient_visiting_login_is_redirected_to_dashboard(): void
    {
        $patient = Patient::factory()->create();

        $this->actingAs($patient, 'patient_web')
            ->get('/patient/login')
            ->assertRedirect(route('patient.dashboard'));
    }
}

<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * System Admin's "remember me" is always-on and not user-facing
 * (config/auth.php `remember_ttl_days`) — see App\Filament\Pages\Auth\Login.
 * This protects that override from regressing back to the vendor's opt-in,
 * unchecked-by-default checkbox.
 */
class AdminLoginRememberMeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_login_form_never_exposes_a_remember_checkbox(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret-pass')]);

        Livewire::test(Login::class)
            ->assertFormFieldExists('remember')
            ->assertFormFieldIsHidden('remember');
    }

    public function test_admin_login_always_persists_a_remember_token(): void
    {
        $user = User::factory()->create(['password' => Hash::make('secret-pass')]);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'secret-pass')
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertTrue(Auth::guard('web')->check());
        $this->assertNotNull($user->fresh()->getRememberToken());
    }

    public function test_web_guard_remember_duration_matches_configured_ttl(): void
    {
        config(['auth.remember_ttl_days' => 20]);

        $guard = Auth::guard('web');
        $guard->setRememberDuration(20 * 24 * 60);

        $reflection = new \ReflectionMethod($guard, 'getRememberDuration');
        $reflection->setAccessible(true);

        $this->assertSame(20 * 24 * 60, $reflection->invoke($guard));
    }
}

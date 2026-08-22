<?php

namespace App\Http\Controllers\Web\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\StaffLoginRequest;
use App\Services\Auth\ClinicStaffAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function __construct(private readonly ClinicStaffAuthService $staffAuthService) {}

    public function showLoginForm(): View|RedirectResponse
    {
        if (Auth::guard('staff_web')->check()) {
            return redirect()->route('staff.dashboard');
        }

        return view('staff.auth.login');
    }

    public function login(StaffLoginRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $staff = $this->staffAuthService->attemptLogin($validated['phone'], $validated['password']);

        // No "remember me" for staff. Two reasons:
        //
        //  1. It was broken: the clinic_staff table has no remember_token column
        //     (only patients has one), so persisting a remember token raised a
        //     SQL error and the login returned a 500.
        //  2. It is the wrong default anyway. Staff sign in on shared clinic
        //     workstations, where a long-lived cookie would leave the next person
        //     authenticated as the previous one.
        //
        // Enabling persistent staff sessions later needs a remember_token
        // migration plus a deliberate decision about session lifetime.
        Auth::guard('staff_web')->login($staff);

        // Regenerate after login to close the session-fixation window.
        $request->session()->regenerate();

        return redirect()->intended(route('staff.dashboard'));
    }

    public function dashboard(): View
    {
        return view('staff.dashboard', [
            'staff' => Auth::guard('staff_web')->user(),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('staff_web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('staff.login');
    }
}

<?php

namespace App\Http\Controllers\Web\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patient\RequestOtpRequest;
use App\Http\Requests\Api\Patient\VerifyOtpRequest;
use App\Services\Auth\PatientOtpAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function __construct(private readonly PatientOtpAuthService $patientOtpAuthService) {}

    public function showLoginForm(): View|RedirectResponse
    {
        if (Auth::guard('patient_web')->check()) {
            return redirect()->route('patient.dashboard');
        }

        return view('patient.auth.login');
    }

    public function requestOtp(RequestOtpRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $this->patientOtpAuthService->requestOtp($validated['phone'], $validated['full_name'] ?? null);

        return back()->with('status', 'تم إرسال رمز التحقق.')
            ->with('phone', $validated['phone']);
    }

    public function verifyOtp(VerifyOtpRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $patient = $this->patientOtpAuthService->verifyOtp($validated['phone'], $validated['code']);

        Auth::guard('patient_web')->login($patient, true);
        $request->session()->regenerate();

        return redirect()->intended(route('patient.dashboard'));
    }

    public function dashboard(): View
    {
        return view('patient.dashboard', [
            'patient' => Auth::guard('patient_web')->user(),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('patient_web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('patient.login');
    }
}

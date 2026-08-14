<?php

namespace App\Http\Controllers\Web\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patient\RequestOtpRequest;
use App\Http\Requests\Api\Patient\VerifyOtpRequest;
use App\Models\Patient;
use App\Services\Auth\OtpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function __construct(private readonly OtpService $otpService) {}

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

        $patient = Patient::where('phone', $validated['phone'])->first();

        if ($patient && $patient->isVerified()) {
            // Patient exists and is verified; ignore full_name if supplied.
        } elseif ($patient && ! $patient->isVerified()) {
            $patient->update(['full_name' => $validated['full_name']]);
        } else {
            $patient = Patient::create([
                'phone' => $validated['phone'],
                'full_name' => $validated['full_name'],
                'phone_verified_at' => null,
            ]);
        }

        $this->otpService->generate($patient);

        return back()->with('status', 'تم إرسال رمز التحقق.')
            ->with('phone', $validated['phone']);
    }

    public function verifyOtp(VerifyOtpRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $patient = Patient::where('phone', $validated['phone'])->first();

        if (! $patient) {
            throw ValidationException::withMessages([
                'phone' => 'لا يوجد طلب فعّال لهذا الرقم. الرجاء البدء من جديد.',
            ]);
        }

        $this->otpService->verify($patient, $validated['code']);

        if (! $patient->isVerified()) {
            $patient->update(['phone_verified_at' => now()]);
        }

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

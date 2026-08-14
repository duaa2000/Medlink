<?php

namespace App\Http\Controllers\Api\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patient\RequestOtpRequest;
use App\Http\Requests\Api\Patient\VerifyOtpRequest;
use App\Services\Auth\PatientOtpAuthService;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function __construct(private readonly PatientOtpAuthService $patientOtpAuthService) {}

    public function requestOtp(RequestOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->patientOtpAuthService->requestOtp($validated['phone'], $validated['full_name'] ?? null);

        return response()->json([
            'message' => 'تم إرسال رمز التحقق.',
            'is_new_registration' => ! $result['patient']->isVerified(),
            'debug_otp' => app()->environment('local', 'testing') ? $result['code'] : null,
        ]);
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $patient = $this->patientOtpAuthService->verifyOtp($validated['phone'], $validated['code']);
        $token = $patient->createToken('patient-app')->plainTextToken;

        return response()->json([
            'message' => 'تم التحقق بنجاح.',
            'token' => $token,
            'patient' => $patient,
        ]);
    }
}
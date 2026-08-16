<?php

namespace App\Http\Controllers\Api\Patient;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Patient\RequestOtpRequest;
use App\Http\Requests\Api\Patient\VerifyOtpRequest;
use App\Services\Auth\ApiTokenService;
use App\Services\Auth\PatientOtpAuthService;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function __construct(
        private readonly PatientOtpAuthService $patientOtpAuthService,
        private readonly ApiTokenService $apiTokenService,
    ) {}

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
        $tokenPair = $this->apiTokenService->issueFor(
            $patient,
            $request->header('User-Agent', 'patient-mobile'),
            $request->ip(),
            ['*'],
        );

        return response()->json([
            'message' => 'تم التحقق بنجاح.',
            'token_type' => 'Bearer',
            'access_token' => $tokenPair->accessToken,
            'token' => $tokenPair->accessToken,
            'expires_in' => $tokenPair->accessTokenExpiresIn,
            'refresh_token' => $tokenPair->refreshToken,
            'refresh_expires_in' => $tokenPair->refreshTokenExpiresIn,
            'patient' => $patient,
        ]);
    }
}
<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\StaffLoginRequest;
use App\Services\Auth\ApiTokenService;
use App\Services\Auth\ClinicStaffAuthService;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function __construct(
        private readonly ClinicStaffAuthService $staffAuthService,
        private readonly ApiTokenService $apiTokenService,
    ) {}

    public function login(StaffLoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $staff = $this->staffAuthService->attemptLogin($validated['phone'], $validated['password']);

        $tokenPair = $this->apiTokenService->issueFor(
            $staff,
            $request->header('User-Agent', 'staff-mobile'),
            $request->ip(),
            ['*'],
        );

        return response()->json([
            'message' => 'تم تسجيل الدخول بنجاح.',
            'token_type' => 'Bearer',
            'access_token' => $tokenPair->accessToken,
            'token' => $tokenPair->accessToken,
            'expires_in' => $tokenPair->accessTokenExpiresIn,
            'refresh_token' => $tokenPair->refreshToken,
            'refresh_expires_in' => $tokenPair->refreshTokenExpiresIn,
            'staff' => $staff,
        ]);
    }
}

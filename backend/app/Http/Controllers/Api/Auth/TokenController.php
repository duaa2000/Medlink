<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Requests\Api\Auth\RefreshTokenRequest;
use App\Services\Auth\ApiTokenService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Laravel\Sanctum\Sanctum;

class TokenController extends Controller
{
    public function __construct(private readonly ApiTokenService $tokenService) {}

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        try {
            $tokenPair = $this->tokenService->refresh($request->input('refresh_token'));

            return response()->json([
                'message' => 'Token refreshed successfully.',
                'token_type' => 'Bearer',
                'access_token' => $tokenPair->accessToken,
                'token' => $tokenPair->accessToken,
                'expires_in' => $tokenPair->accessTokenExpiresIn,
                'refresh_token' => $tokenPair->refreshToken,
                'refresh_expires_in' => $tokenPair->refreshTokenExpiresIn,
            ]);
        } catch (AuthenticationException) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
    }

    public function logout(Request $request): JsonResponse
    {

        $user = $request->user();

        if ($user && method_exists($user, 'currentAccessToken')) {
            $token = $user->currentAccessToken();
        }

        if ($token) {
            $this->tokenService->revokeCurrentAccessToken($token);
            $this->tokenService->revokeRefreshTokenForCurrentSession($token);
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }
}

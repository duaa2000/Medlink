<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Auth\RefreshTokenRequest;
use App\Services\Auth\ApiTokenService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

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

        $token = $user && method_exists($user, 'currentAccessToken')
            ? $user->currentAccessToken()
            : null;

        // Only a real personal access token can be revoked. Session-authenticated
        // requests yield a TransientToken, which has no database row.
        if ($token instanceof PersonalAccessToken) {
            // Order matters. refresh_tokens.last_access_token_id is a foreign key
            // declared ON DELETE SET NULL, so deleting the access token first
            // erases the only link to the refresh token — the lookup below would
            // then match nothing and leave a live refresh token behind after
            // logout, letting anyone holding it mint new access tokens.
            $this->tokenService->revokeRefreshTokenForCurrentSession($token);
            $this->tokenService->revokeCurrentAccessToken($token);
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }
}

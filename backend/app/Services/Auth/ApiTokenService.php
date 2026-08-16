<?php

namespace App\Services\Auth;

use App\Models\RefreshToken;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class ApiTokenService
{
    public function issueFor(
        Authenticatable $user,
        string $deviceName,
        ?string $ipAddress = null,
        array $abilities = [],
    ): TokenPair {
        $this->assertCanIssueTokens($user);

        return DB::transaction(function () use ($user, $deviceName, $ipAddress, $abilities) {
            if (! method_exists($user, 'createToken')) {
                throw new \RuntimeException('This model does not support Sanctum API tokens.');
            }
            $tokenRecord = $user->createToken('api-access', $abilities);

            $rawRefreshToken = $this->generateOpaqueToken();
            $refreshTokenHash = hash('sha256', $rawRefreshToken);

            RefreshToken::query()->create([
                'tokenable_type' => $user::class,
                'tokenable_id' => $user->getAuthIdentifier(),
                'token_hash' => $refreshTokenHash,
                'device_name' => $this->normalizeDeviceName($deviceName),
                'ip_address' => $this->normalizeIpAddress($ipAddress),
                'last_access_token_id' => $tokenRecord->accessToken->id,
                'expires_at' => now()->addDays((int) config('auth_tokens.refresh_token_ttl_days', 30)),
                'revoked_at' => null,
            ]);

            return new TokenPair(
                $tokenRecord->plainTextToken,
                $rawRefreshToken,
                $this->accessTokenLifetimeSeconds(),
                $this->refreshTokenLifetimeSeconds(),
            );
        });
    }

    public function refresh(string $rawRefreshToken, ?string $ipAddress = null, ?string $deviceName = null): TokenPair
    {
        $tokenHash = hash('sha256', $rawRefreshToken);

        return DB::transaction(function () use ($tokenHash, $ipAddress, $deviceName) {
            $refreshToken = RefreshToken::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if (! $refreshToken) {
                throw new AuthenticationException('Unauthenticated.');
            }

            if (! is_null($refreshToken->revoked_at)) {
                throw new AuthenticationException('Unauthenticated.');
            }

            if ($refreshToken->expires_at && $refreshToken->expires_at->isPast()) {
                throw new AuthenticationException('Unauthenticated.');
            }

            $user = $refreshToken->tokenable()->first();

            if (! $user || ! $this->isEligibleForApiAuthentication($user)) {
                throw new AuthenticationException('Unauthenticated.');
            }

            $refreshToken->update([
                'revoked_at' => now(),
                'ip_address' => $this->normalizeIpAddress($ipAddress) ?? $refreshToken->ip_address,
                'device_name' => $this->normalizeDeviceName($deviceName ?? (string) $refreshToken->device_name),
            ]);

            $oldAccessToken = $refreshToken->lastAccessToken()->first();
            if ($oldAccessToken) {
                $oldAccessToken->delete();
            }

            $abilities = $this->resolveAbilities($refreshToken);
            $issuedToken = $user->createToken('api-access', $abilities);
            $newRawRefreshToken = $this->generateOpaqueToken();

            RefreshToken::query()->create([
                'tokenable_type' => $user::class,
                'tokenable_id' => $user->getAuthIdentifier(),
                'token_hash' => hash('sha256', $newRawRefreshToken),
                'device_name' => $this->normalizeDeviceName((string) $refreshToken->device_name),
                'ip_address' => $this->normalizeIpAddress($ipAddress) ?? $refreshToken->ip_address,
                'last_access_token_id' => $issuedToken->accessToken->id,
                'expires_at' => now()->addDays((int) config('auth_tokens.refresh_token_ttl_days', 30)),
                'revoked_at' => null,
            ]);

            return new TokenPair(
                $issuedToken->plainTextToken,
                $newRawRefreshToken,
                $this->accessTokenLifetimeSeconds(),
                $this->refreshTokenLifetimeSeconds(),
            );
        });
    }

    public function revokeCurrentAccessToken(PersonalAccessToken $token): void
    {
        $token->delete();
    }

    public function revokeRefreshTokenForCurrentSession(PersonalAccessToken $token): void
    {
        $refreshToken = RefreshToken::query()
            ->where('last_access_token_id', $token->id)
            ->first();

        if ($refreshToken && is_null($refreshToken->revoked_at)) {
            $refreshToken->update(['revoked_at' => now()]);
        }
    }

    protected function assertCanIssueTokens(Authenticatable $user): void
    {
        if (! method_exists($user, 'createToken')) {
            throw new \RuntimeException('The authenticatable model does not support Sanctum API tokens.');
        }

        if (! $this->isEligibleForApiAuthentication($user)) {
            throw new AuthenticationException('Unauthenticated.');
        }
    }

    protected function isEligibleForApiAuthentication(Authenticatable $user): bool
    {
        if (property_exists($user, 'is_active') && $user->is_active === false) {
            return false;
        }

        if (method_exists($user, 'isActive') && ! $user->isActive()) {
            return false;
        }

        return true;
    }

    protected function resolveAbilities(RefreshToken $refreshToken): array
    {
        $token = $refreshToken->lastAccessToken()->first();

        if (! $token || empty($token->abilities)) {
            return [];
        }

        $abilities = json_decode((string) $token->abilities, true);

        return is_array($abilities) ? $abilities : [];
    }

    protected function normalizeDeviceName(string $deviceName): string
    {
        $value = trim($deviceName);

        if ($value === '') {
            $value = 'unknown-device';
        }

        return mb_substr($value, 0, 150);
    }

    protected function normalizeIpAddress(?string $ipAddress): ?string
    {
        if (! is_string($ipAddress) || trim($ipAddress) === '') {
            return null;
        }

        return mb_substr(trim($ipAddress), 0, 45);
    }

    protected function generateOpaqueToken(): string
    {
        return bin2hex(random_bytes(64));
    }

    protected function accessTokenLifetimeSeconds(): int
    {
        return (int) max(1, (int) config('auth_tokens.access_token_ttl_minutes', config('sanctum.expiration', 60)) * 60);
    }

    protected function refreshTokenLifetimeSeconds(): int
    {
        return (int) max(1, (int) config('auth_tokens.refresh_token_ttl_days', 30) * 24 * 60 * 60);
    }
}

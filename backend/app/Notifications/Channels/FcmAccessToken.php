<?php

namespace App\Notifications\Channels;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Mints the OAuth2 bearer token FCM's HTTP v1 API requires, from the project's
 * service-account credentials.
 *
 * Hand-rolled rather than pulled from a Firebase SDK: the whole exchange is one
 * signed JWT and one token request, and PHP's bundled `openssl` already signs
 * RS256. Adding an SDK for it would bring a large dependency tree into a
 * medical application for perhaps forty lines of code (CLAUDE.md §12).
 *
 * The credentials file is read from a path in config and never committed; the
 * private key is used only to sign and is never logged, cached or returned.
 */
class FcmAccessToken
{
    /**
     * Public so operations can invalidate a token after rotating the service
     * account, and so tests can exercise the send path without a real key.
     */
    public const CACHE_KEY = 'fcm:access-token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const LIFETIME_SECONDS = 3600;

    /**
     * A cached bearer token, minted on demand.
     *
     * Cached slightly short of its real lifetime so a token never expires
     * mid-flight between this call and the send that uses it.
     */
    public function get(): string
    {
        return Cache::remember(
            self::CACHE_KEY,
            self::LIFETIME_SECONDS - 300,
            fn (): string => $this->mint(),
        );
    }

    private function mint(): string
    {
        $credentials = $this->credentials();

        $assertion = $this->signedAssertion(
            (string) $credentials['client_email'],
            (string) $credentials['private_key'],
            (string) ($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
        );

        $response = Http::asForm()
            ->timeout((int) config('notifications.fcm.timeout', 10))
            ->post((string) ($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token'), [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);

        $accessToken = $response->json('access_token');

        if (! $response->successful() || ! is_string($accessToken)) {
            // Deliberately carries no response body: a failed token exchange
            // can echo request material, and this message reaches the logs.
            throw new RuntimeException('FCM token exchange failed with status '.$response->status().'.');
        }

        return $accessToken;
    }

    /**
     * @return array<string, mixed>
     */
    private function credentials(): array
    {
        $path = (string) config('notifications.fcm.credentials', '');

        if ($path === '' || ! is_readable($path)) {
            throw new RuntimeException('FCM credentials file is not configured or not readable.');
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded) || ! isset($decoded['client_email'], $decoded['private_key'])) {
            throw new RuntimeException('FCM credentials file is malformed.');
        }

        return $decoded;
    }

    private function signedAssertion(string $clientEmail, string $privateKey, string $tokenUri): string
    {
        $issuedAt = time();

        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = $this->base64Url(json_encode([
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $issuedAt,
            'exp' => $issuedAt + self::LIFETIME_SECONDS,
        ], JSON_THROW_ON_ERROR));

        $signature = '';

        if (! openssl_sign($header.'.'.$claims, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign the FCM service-account assertion.');
        }

        return $header.'.'.$claims.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

<?php

namespace App\Services\Auth;

final readonly class TokenPair
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $accessTokenExpiresIn,
        public int $refreshTokenExpiresIn,
    ) {}
}

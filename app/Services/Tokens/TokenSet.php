<?php

namespace App\Services\Tokens;

use Illuminate\Support\Carbon;

/**
 * The credentials of one consent at a point in time. Never logged or
 * serialized to the browser - only the token manager and refreshers see it.
 */
final class TokenSet
{
    public function __construct(
        public readonly ?string $accessToken,
        public readonly ?string $refreshToken = null,
        public readonly ?Carbon $expiresAt = null,
        public readonly ?Carbon $refreshExpiresAt = null,
    ) {}

    /**
     * A provider response merged over the previous tokens. A refresh that
     * returns no new refresh token means the old one is still the one to
     * use (with its known end date). Expiry dates are never carried over to
     * a different token and never invented: a new access token without
     * expires_in has an unknown expiry (null).
     */
    public function merge(TokenSet $issued): self
    {
        $newAccess = $issued->accessToken && $issued->accessToken !== $this->accessToken;
        $newRefresh = $issued->refreshToken && $issued->refreshToken !== $this->refreshToken;

        return new self(
            $issued->accessToken ?: $this->accessToken,
            $issued->refreshToken ?: $this->refreshToken,
            $newAccess ? $issued->expiresAt : ($issued->expiresAt ?? $this->expiresAt),
            $newRefresh ? $issued->refreshExpiresAt : ($issued->refreshExpiresAt ?? $this->refreshExpiresAt),
        );
    }

    public function __debugInfo(): array
    {
        return [
            'accessToken' => $this->accessToken ? '[redacted]' : null,
            'refreshToken' => $this->refreshToken ? '[redacted]' : null,
            'expiresAt' => $this->expiresAt?->toIso8601String(),
            'refreshExpiresAt' => $this->refreshExpiresAt?->toIso8601String(),
        ];
    }
}

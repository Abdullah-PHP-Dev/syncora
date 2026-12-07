<?php

namespace App\Services\Tokens;

/**
 * Outcome of one refresh attempt. `error` is a short provider reason
 * ("invalid_grant: refresh token expired") - never a token or a raw body.
 */
final class RefreshResult
{
    /** New tokens issued and saved. */
    public const REFRESHED = 'refreshed';

    /** The current token is fine (or another worker just refreshed it). */
    public const NOT_NEEDED = 'not_needed';

    /** The provider offers no server-side refresh for this token. */
    public const UNSUPPORTED = 'unsupported';

    /** The provider rejected the grant: the customer must sign in again. */
    public const REAUTH_REQUIRED = 'reauth_required';

    /** The customer removed the app's access at the provider. */
    public const REVOKED = 'revoked';

    /** Outage, rate limit, timeout or our own app config: retry later, the customer did nothing wrong. */
    public const FAILED = 'failed';

    private function __construct(
        public readonly string $status,
        public readonly ?TokenSet $tokens = null,
        public readonly ?string $error = null,
        public readonly ?int $httpStatus = null,
    ) {}

    public static function refreshed(TokenSet $tokens): self
    {
        return new self(self::REFRESHED, $tokens);
    }

    public static function notNeeded(?TokenSet $tokens = null): self
    {
        return new self(self::NOT_NEEDED, $tokens);
    }

    public static function unsupported(?string $reason = null, ?TokenSet $tokens = null): self
    {
        return new self(self::UNSUPPORTED, $tokens, $reason);
    }

    public static function reauthRequired(string $reason, ?int $httpStatus = null): self
    {
        return new self(self::REAUTH_REQUIRED, null, $reason, $httpStatus);
    }

    public static function revoked(string $reason, ?int $httpStatus = null): self
    {
        return new self(self::REVOKED, null, $reason, $httpStatus);
    }

    public static function failed(string $reason, ?int $httpStatus = null): self
    {
        return new self(self::FAILED, null, $reason, $httpStatus);
    }

    /** The caller may go ahead with the API call (current or new token). */
    public function usable(): bool
    {
        return in_array($this->status, [self::REFRESHED, self::NOT_NEEDED, self::UNSUPPORTED], true);
    }

    /** Only these need the customer to act. */
    public function needsCustomer(): bool
    {
        return in_array($this->status, [self::REAUTH_REQUIRED, self::REVOKED], true);
    }

    /** What a failed post / action shows: who has to act, plus the short reason. */
    public function customerMessage(string $platform): string
    {
        $message = $this->needsCustomer()
            ? "{$platform} connection expired or was revoked - reconnect it in Connections."
            : "Could not renew the {$platform} access token right now - it will be retried automatically.";

        return $this->error ? $message.' ('.$this->error.')' : $message;
    }

    public function accessToken(): ?string
    {
        return $this->tokens?->accessToken;
    }
}

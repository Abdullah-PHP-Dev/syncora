<?php

namespace App\Services\Tokens;

/**
 * When the scheduler refreshes a provider's tokens ahead of need.
 *
 *  - refreshWithin: refresh once the access token expires within this many
 *    seconds (long-lived tokens: Threads, Instagram, LinkedIn, Pinterest).
 *  - keepAliveAfter: refresh when the last refresh is older than this, even
 *    if the access token is fine - keeps rotating / unused refresh tokens
 *    from lapsing (X, TikTok, Snapchat, Google's six-month idle rule).
 *  - minTokenAge: the provider refuses to refresh a younger token
 *    (Threads / Instagram: 24 hours).
 *
 * Short-lived access tokens (X 2h, Snapchat 30 min, Google 1h) are not
 * refreshed just because they expired: the next API call refreshes them on
 * demand, so idle accounts don't cause a refresh every hour.
 */
final class RefreshPolicy
{
    public const MODE_REFRESH_TOKEN = 'refresh_token';

    public const MODE_ACCESS_TOKEN = 'access_token';

    public const MODE_NONE = 'none';

    public function __construct(
        public readonly string $mode,
        public readonly ?int $refreshWithin = null,
        public readonly ?int $keepAliveAfter = null,
        public readonly int $minTokenAge = 0,
        public readonly ?int $assumedLifetime = null,
    ) {}

    public static function none(): self
    {
        return new self(self::MODE_NONE);
    }

    public function automatic(): bool
    {
        return $this->mode !== self::MODE_NONE;
    }
}

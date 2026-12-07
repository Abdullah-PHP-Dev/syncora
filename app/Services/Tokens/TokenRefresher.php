<?php

namespace App\Services\Tokens;

/**
 * One per provider token type. A refresher only talks to the provider: the
 * token manager decides when to call it, holds the lock and saves the result.
 */
interface TokenRefresher
{
    /** Stable key for logs and the capability matrix ("x", "tiktok.login_kit"). */
    public function key(): string;

    public function supports(TokenContext $context): bool;

    public function policy(): RefreshPolicy;

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult;
}

<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * Threads: long-lived (60-day) token, renewed with
 * GET graph.threads.net/refresh_access_token?grant_type=th_refresh_token
 * once at least 24 hours old and unexpired. No app secret involved.
 */
class ThreadsRefresher extends AbstractRefresher
{
    public const LIFETIME = 60 * 86400;

    public function key(): string
    {
        return 'threads';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'threads';
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_ACCESS_TOKEN, refreshWithin: 20 * 86400, minTokenAge: 86400, assumedLifetime: self::LIFETIME);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->accessToken) {
            return RefreshResult::reauthRequired('No access token stored.');
        }
        if ($current->expiresAt && $current->expiresAt->isPast()) {
            return RefreshResult::reauthRequired('The 60-day token expired before it could be renewed.');
        }

        $response = $this->call(fn () => Http::timeout(self::TIMEOUT)->get('https://graph.threads.net/refresh_access_token', [
            'grant_type' => 'th_refresh_token',
            'access_token' => $current->accessToken,
        ]));

        if ($response instanceof RefreshResult) {
            return $response;
        }

        return $response->successful() && $response->json('access_token')
            ? RefreshResult::refreshed(new TokenSet((string) $response->json('access_token'), null, $this->expiry($response->json('expires_in'))))
            : $this->classifyGraphError($response);
    }
}

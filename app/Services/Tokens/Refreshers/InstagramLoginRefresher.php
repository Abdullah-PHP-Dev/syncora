<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\MetaDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * Instagram API with Instagram Login: long-lived (60-day) token, renewed
 * with GET graph.instagram.com/refresh_access_token?grant_type=ig_refresh_token
 * once it is at least 24 hours old and still valid. No app secret involved.
 */
class InstagramLoginRefresher extends AbstractRefresher
{
    public const LIFETIME = 60 * 86400;

    public function key(): string
    {
        return 'instagram.login';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'instagram'
            && ($context->step === MetaDriver::INSTAGRAM_LOGIN || ($context->metadata['settings']['auth_type'] ?? null) === 'instagram_login');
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

        $response = $this->call(fn () => Http::timeout(self::TIMEOUT)->get('https://graph.instagram.com/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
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

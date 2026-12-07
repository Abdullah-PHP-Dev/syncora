<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\XDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * X OAuth 2.0 (posting and DMs share one consent and one account row):
 * POST api.x.com/2/oauth2/token grant_type=refresh_token, HTTP Basic client
 * auth (confidential client). Requires the offline.access scope. The refresh
 * token rotates on every use, so posting and DMs must never refresh at the
 * same time - the token manager's lock guarantees that.
 *
 * X Ads uses OAuth 1.0a tokens that don't expire: left alone.
 */
class XRefresher extends AbstractRefresher
{
    public function key(): string
    {
        return 'x';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'x' && $context->step !== XDriver::ADS;
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_REFRESH_TOKEN, keepAliveAfter: 90 * 86400);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->refreshToken) {
            return $current->expiresAt && $current->expiresAt->isPast()
                ? RefreshResult::reauthRequired('Access token expired and no refresh token was granted (offline.access).')
                : RefreshResult::unsupported('No refresh token (offline.access not granted).', $current);
        }

        $url = adminSetting('posts.x.token_url') ?: (adminSetting('messaging.x.token_url') ?: 'https://api.x.com/2/oauth2/token');
        $clientId = (string) adminSetting('posts.x.client_id');

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)
            ->withBasicAuth($clientId, (string) adminSetting('posts.x.client_secret'))
            ->post($url, ['grant_type' => 'refresh_token', 'refresh_token' => $current->refreshToken, 'client_id' => $clientId]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

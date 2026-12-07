<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use App\Support\Connections\GoogleClient;
use Illuminate\Support\Facades\Http;

/**
 * Google (YouTube, Ads, Analytics, Search Console, Business Profile - one
 * offline consent): POST oauth2.googleapis.com/token grant_type=refresh_token
 * with the client that issued the token. Google doesn't rotate refresh
 * tokens, but drops ones unused for six months - hence the monthly
 * keep-alive. invalid_grant = revoked, expired or (Testing apps) 7 days old.
 */
class GoogleRefresher extends AbstractRefresher
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function key(): string
    {
        return 'google';
    }

    public function supports(TokenContext $context): bool
    {
        return in_array($context->platform, ['google', 'youtube'], true);
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_REFRESH_TOKEN, keepAliveAfter: 90 * 86400);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->refreshToken) {
            return RefreshResult::reauthRequired('No refresh token stored (offline access was not granted).');
        }

        $app = in_array($context->providerApp, ['posts.google', 'ads.google'], true)
            ? $context->providerApp
            : ($context->accountType === 'ad_account' ? 'ads.google' : 'posts.google');
        $client = GoogleClient::credentials($app);

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'refresh_token' => $current->refreshToken,
        ]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

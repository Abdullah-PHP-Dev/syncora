<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\PinterestDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Support\Ads\PinterestApi;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * Pinterest v5: POST /v5/oauth/token grant_type=refresh_token with HTTP
 * Basic client auth. The refresh token rotates on each refresh - the old one
 * is spent - so the returned refresh_token must be saved (the previous code
 * dropped it, which broke the connection at the next refresh).
 */
class PinterestRefresher extends AbstractRefresher
{
    public function key(): string
    {
        return 'pinterest';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'pinterest';
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_REFRESH_TOKEN, refreshWithin: 5 * 86400);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->refreshToken) {
            return RefreshResult::reauthRequired('No refresh token stored.');
        }

        // Ad-account consents may use a separate ads app (ads.pinterest.*,
        // falling back to posts.pinterest.*).
        $app = $context->providerApp === 'ads.pinterest' || $context->step === PinterestDriver::ADS || $context->accountType === 'ad_account' ? 'ads' : 'posts';

        // continuous_refresh: required for apps created before 2025-09-25,
        // or Pinterest stops issuing new refresh tokens.
        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)
            ->withBasicAuth((string) PinterestApi::setting('client_id', $app), (string) PinterestApi::setting('client_secret', $app))
            ->post(PinterestApi::tokenUrl($app), ['grant_type' => 'refresh_token', 'refresh_token' => $current->refreshToken, 'continuous_refresh' => 'true']));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

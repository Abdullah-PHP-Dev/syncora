<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\LinkedInDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * LinkedIn: POST www.linkedin.com/oauth/v2/accessToken grant_type=refresh_token.
 * Only apps LinkedIn approved for programmatic refresh receive a refresh
 * token (refresh_token_expires_in ~365 days, not extended by refreshing).
 * Without one there is nothing to refresh: the customer re-authorizes when
 * the 60-day access token lapses (reauthorization fallback, warned 7 days ahead).
 *
 * Posting (posts.linkedin) and Advertising (ads.linkedin) are two apps; a
 * refresh token only works with the app that issued it.
 */
class LinkedInRefresher extends AbstractRefresher
{
    public function key(): string
    {
        return 'linkedin';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'linkedin';
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_REFRESH_TOKEN, refreshWithin: 7 * 86400);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->refreshToken) {
            return $current->expiresAt && $current->expiresAt->isPast()
                ? RefreshResult::reauthRequired('Access token expired and LinkedIn issued no refresh token for this app.')
                : RefreshResult::unsupported('No refresh token issued (programmatic refresh not enabled for this app); reconnect when the token lapses.', $current);
        }

        $app = in_array($context->providerApp, ['posts.linkedin', 'ads.linkedin'], true)
            ? $context->providerApp
            : ($context->step === LinkedInDriver::ADS ? 'ads.linkedin' : 'posts.linkedin');

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post('https://www.linkedin.com/oauth/v2/accessToken', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $current->refreshToken,
            'client_id' => (string) adminSetting($app.'.client_id'),
            'client_secret' => (string) adminSetting($app.'.client_secret'),
        ]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

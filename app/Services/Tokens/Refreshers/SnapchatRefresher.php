<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * Snapchat Marketing API: access tokens last about 30 minutes; POST
 * accounts.snapchat.com/login/oauth2/access_token grant_type=refresh_token.
 * A returned refresh_token replaces the old one; one consent's token is
 * shared by every ad account it produced.
 */
class SnapchatRefresher extends AbstractRefresher
{
    public const TOKEN_URL = 'https://accounts.snapchat.com/login/oauth2/access_token';

    public function key(): string
    {
        return 'snapchat';
    }

    public function supports(TokenContext $context): bool
    {
        return $context->platform === 'snapchat';
    }

    public function policy(): RefreshPolicy
    {
        return new RefreshPolicy(RefreshPolicy::MODE_REFRESH_TOKEN);
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        if (! $current->refreshToken) {
            return RefreshResult::reauthRequired('No refresh token stored.');
        }

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(adminSetting('ads.snapchat.access_token') ?: self::TOKEN_URL, [
            'client_id' => (string) adminSetting('ads.snapchat.client_id'),
            'client_secret' => (string) adminSetting('ads.snapchat.client_secret'),
            'refresh_token' => $current->refreshToken,
            'grant_type' => 'refresh_token',
        ]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

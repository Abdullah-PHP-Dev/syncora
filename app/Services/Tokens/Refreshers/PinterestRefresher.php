<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Tokens\RefreshPolicy;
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

        $url = adminSetting('posts.pinterest.token_url') ?: 'https://api.pinterest.com/v5/oauth/token';

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)
            ->withBasicAuth((string) adminSetting('posts.pinterest.client_id'), (string) adminSetting('posts.pinterest.client_secret'))
            ->post($url, ['grant_type' => 'refresh_token', 'refresh_token' => $current->refreshToken]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response);
    }
}

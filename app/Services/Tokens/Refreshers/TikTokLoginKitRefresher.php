<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\TikTokDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * TikTok Login Kit (posting app, posts.tiktok):
 * POST open.tiktokapis.com/v2/oauth/token/ grant_type=refresh_token.
 * The refresh token rotates - the response's refresh_token replaces the one
 * sent - and refresh_expires_in is its remaining life. A rejected refresh
 * comes back as HTTP 200 with {"error": "invalid_grant"}.
 */
class TikTokLoginKitRefresher extends AbstractRefresher
{
    public function key(): string
    {
        return 'tiktok.login_kit';
    }

    public function supports(TokenContext $context): bool
    {
        if ($context->platform !== 'tiktok') {
            return false;
        }

        // Pre-Hub rows (no connection) are Login Kit accounts unless marked as a Business account.
        return $context->step === TikTokDriver::LOGIN_KIT
            || ($context->step === null && $context->accountType !== 'tiktok_business');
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

        $response = $this->call(fn () => Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post('https://open.tiktokapis.com/v2/oauth/token/', [
            'client_key' => (string) adminSetting('posts.tiktok.client_id'),
            'client_secret' => (string) adminSetting('posts.tiktok.client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => $current->refreshToken,
        ]));

        return $response instanceof RefreshResult ? $response : $this->fromOAuthResponse($response, 'refresh_expires_in');
    }
}

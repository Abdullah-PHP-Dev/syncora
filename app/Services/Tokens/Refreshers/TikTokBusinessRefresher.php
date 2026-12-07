<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\TikTokDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;
use Illuminate\Support\Facades\Http;

/**
 * TikTok account-holder authorization on the Business API (comments,
 * ads.tiktok app): POST tt_user/oauth2/refresh_token/. Rotating refresh
 * token. The Business API answers HTTP 200 with code != 0 on errors.
 *
 * Advertiser tokens (tiktok.business step) don't expire and have no refresh
 * token - not handled here.
 */
class TikTokBusinessRefresher extends AbstractRefresher
{
    public const BASE = 'https://business-api.tiktok.com/open_api/v1.3/';

    public function key(): string
    {
        return 'tiktok.business_user';
    }

    public function supports(TokenContext $context): bool
    {
        if ($context->platform !== 'tiktok') {
            return false;
        }

        return $context->step === TikTokDriver::COMMENTS
            || ($context->step === null && $context->accountType === 'tiktok_business');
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

        $response = $this->call(fn () => Http::acceptJson()->timeout(self::TIMEOUT)->post(self::BASE.'tt_user/oauth2/refresh_token/', [
            'client_id' => (string) adminSetting('ads.tiktok.client_id'),
            'client_secret' => (string) adminSetting('ads.tiktok.client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => $current->refreshToken,
        ]));

        if ($response instanceof RefreshResult) {
            return $response;
        }

        $data = (array) ($response->json('data') ?? []);

        if ($response->successful() && (int) $response->json('code', -1) === 0 && ! empty($data['access_token'])) {
            return RefreshResult::refreshed(new TokenSet(
                (string) $data['access_token'],
                ! empty($data['refresh_token']) ? (string) $data['refresh_token'] : null,
                $this->expiry($data['expires_in'] ?? null),
                $this->expiry($data['refresh_token_expires_in'] ?? $data['refresh_expires_in'] ?? null),
            ));
        }

        $status = $response->status();
        $reason = $this->reason('code '.$response->json('code', '?'), $response->json('message'), $status);

        if ($status === 429 || $status >= 500) {
            return RefreshResult::failed($reason, $status);
        }

        // Business API codes aren't OAuth codes; a rejected refresh token says so in the message.
        return preg_match('/refresh.?token|expired|invalid.*token|authoriz|revok/i', (string) $response->json('message'))
            ? RefreshResult::reauthRequired($reason, $status)
            : RefreshResult::failed($reason, $status);
    }
}

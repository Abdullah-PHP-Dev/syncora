<?php

namespace App\Services\Connections\Drivers;

use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Support\Ads\PinterestApi;
use App\Support\Connections\HubReturn;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pinterest, two consents on one Pinterest app:
 * - Login: posting + insights (posts.pinterest) - profile, boards, Pins.
 * - Ads: ad accounts, campaigns and reporting (ads.pinterest, falling back
 *   to posts.pinterest credentials - see PinterestApi::setting()).
 * PinterestApi refreshes the tokens (continuous refresh), so validation
 * mirrors them; the refresh token's own lifetime governs status. No
 * documented revoke: disconnect is local.
 */
class PinterestDriver extends MirroredTokenDriver
{
    public const LOGIN = 'pinterest.login';
    public const ADS = 'pinterest.ads';

    public function platform(): string
    {
        return 'pinterest';
    }

    public function label(): string
    {
        return 'Pinterest';
    }

    public function presentation(): array
    {
        return [
            'subtitle' => __('connections.platforms.pinterest.subtitle'),
            'icons' => [['icon' => 'bxl-pinterest', 'brand' => 'pinterest']],
            'connect_label' => __('connections.platforms.pinterest.connect_label'),
            'empty_title' => __('connections.platforms.pinterest.empty_title'),
            'empty_text' => __('connections.platforms.pinterest.empty_text'),
            'benefits' => ['posting', 'ads', 'insights'],
            'asset_groups' => [
                'pinterest_account' => ['label' => __('connections.platforms.pinterest.groups.pinterest_account'), 'icon' => 'bxl-pinterest', 'brand' => 'pinterest', 'capabilities' => ['posting', 'insights']],
                'pinterest_ads' => ['label' => __('connections.platforms.pinterest.groups.pinterest_ads'), 'icon' => 'bx-bullseye', 'brand' => 'pinterest', 'capabilities' => ['ads']],
            ],
            'step_icons' => [
                self::LOGIN => ['icon' => 'bxl-pinterest', 'brand' => 'pinterest'],
                self::ADS => ['icon' => 'bx-bullseye', 'brand' => 'pinterest'],
            ],
        ];
    }

    public function assetKind(SocialAccount $asset): string
    {
        return $asset->has_ads_permission && ! $asset->has_posting_permission ? 'pinterest_ads' : 'pinterest_account';
    }

    public function stepFor(string $capability): string
    {
        return $capability === 'ads' ? self::ADS : self::LOGIN;
    }

    public function steps(): array
    {
        return [
            [
                'key' => self::LOGIN,
                'label' => __('connections.platforms.pinterest.steps.login.label'),
                'description' => __('connections.platforms.pinterest.steps.login.description'),
                'primary' => true,
                'available' => (bool) adminSetting('posts.pinterest.client_id'),
            ],
            [
                'key' => self::ADS,
                'label' => __('connections.platforms.pinterest.steps.ads.label'),
                'description' => __('connections.platforms.pinterest.steps.ads.description'),
                'primary' => false,
                'available' => (bool) PinterestApi::setting('client_id'),
            ],
        ];
    }

    public function connect(string $step): Response
    {
        HubReturn::mark();

        return $step === self::ADS
            ? redirect()->route('admin.ads.redirect', 'pinterest')
            : redirect()->route('admin.post-accounts.pinterest.redirect');
    }

    protected function probe(SocialConnection $connection, SocialAccount $asset): ?array
    {
        // Ad account rows check the ad account itself (needs ads:read).
        $path = $this->assetKind($asset) === 'pinterest_ads' && $asset->platform_account_id
            ? 'ad_accounts/' . rawurlencode((string) $asset->platform_account_id)
            : 'user_account';
        $base = rtrim((string) (PinterestApi::setting('base_url', $this->assetKind($asset) === 'pinterest_ads' ? 'ads' : 'posts') ?: PinterestApi::DEFAULT_BASE), '/') . '/';
        $response = Http::withToken($asset->access_token)->acceptJson()->get($base . $path);

        return $this->problemFromStatus($response->status(), $response->json('message'));
    }

    public function disconnect(SocialConnection $connection): void
    {
        $this->disconnectLocally($connection);
    }
}

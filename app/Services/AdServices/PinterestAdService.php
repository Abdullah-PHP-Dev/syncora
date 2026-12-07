<?php

namespace App\Services\AdServices;

use App\Models\Admin\Ad;
use App\Models\Admin\AdAdGroup;
use App\Models\Admin\AdCampaign;
use App\Models\SocialAccount;
use App\Services\Connections\ConnectionRecorder;
use App\Services\Connections\Drivers\PinterestDriver;
use App\Support\Ads\PinterestApi;
use App\Support\Ads\PinterestApiException;
use App\Support\Connections\AccountOwnership;
use App\Support\Connections\GrantedScopes;
use App\Support\Connections\HubReturn;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;

/**
 * Pinterest Ads (API v5): connecting ad accounts, and pause / activate /
 * archive of campaigns. New campaigns are made by PinterestCampaignBuilder;
 * reporting and "Sync now" are PinterestInsightsService.
 *
 * One Pinterest app covers organic and ads; credentials are read from
 * ads.pinterest.* and fall back to posts.pinterest.* (PinterestApi::setting).
 * The ads consent is separate from the posting consent, so ad account rows
 * carry their own tokens.
 */
class PinterestAdService
{
    public const SCOPES = 'ads:read,ads:write,boards:read,pins:read,pins:write,user_accounts:read';

    public const AUTHORIZE_URL = 'https://www.pinterest.com/oauth/';

    public function redirect($platform, $state)
    {
        $url = (PinterestApi::setting('auth_url') ?: self::AUTHORIZE_URL) . '?' . http_build_query([
            'client_id' => PinterestApi::setting('client_id'),
            'redirect_uri' => $this->callbackUrl(),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);

        return Redirect::away($url);
    }

    private function callbackUrl(): string
    {
        return oauthCallbackUrl('admin.ads.platform.callback', 'pinterest');
    }

    /** One SocialAccount row per Pinterest ad account the user can access. */
    public function callback($platform, $state)
    {
        $code = request()->input('code');
        if (! $code) {
            return redirect()->route('admin.ads.dashboard')->with('error', __('pinterest_builder.connect.no_code'));
        }

        $response = Http::asForm()->acceptJson()->timeout(30)
            ->withBasicAuth((string) PinterestApi::setting('client_id'), (string) PinterestApi::setting('client_secret'))
            ->post(PinterestApi::tokenUrl(), [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->callbackUrl(),
                'continuous_refresh' => 'true',
            ]);
        $token = $response->json() ?: [];

        if (! $response->successful() || empty($token['access_token'])) {
            Log::warning('Pinterest ads token exchange failed.', ['status' => $response->status(), 'code' => $token['code'] ?? null]);

            return redirect()->route('admin.ads.dashboard')->with('error', $token['message'] ?? __('pinterest_builder.connect.token_failed'));
        }

        $tokens = PinterestApi::tokenAttributes($token);
        $grantedScopes = GrantedScopes::fromTokenResponse($token);
        $userId = (int) Auth::id();

        // A client on an unsaved row, so the listing uses the new token.
        $probe = new SocialAccount(['user_id' => $userId, 'platform' => 'pinterest', 'access_token' => $tokens['access_token'], 'has_ads_permission' => true]);
        try {
            $adAccounts = (new PinterestApi($probe, rtrim((string) (PinterestApi::setting('base_url') ?: PinterestApi::DEFAULT_BASE), '/') . '/'))
                ->all('ad_accounts', ['include_shared_accounts' => true]);
        } catch (PinterestApiException $e) {
            return redirect()->route('admin.ads.dashboard')->with('error', __('pinterest_builder.connect.list_failed', ['reason' => $e->getMessage()]));
        }

        $assetIds = [];
        foreach ($adAccounts as $adAccount) {
            $id = (string) ($adAccount['id'] ?? '');
            if ($id === '') {
                continue;
            }
            // One account, one workspace: leave out accounts another workspace or organization has.
            if (! AccountOwnership::allows('pinterest', $id, $userId, $adAccount['name'] ?? null)) {
                continue;
            }

            $account = SocialAccount::updateOrCreate(
                ['platform' => 'pinterest', 'platform_account_id' => $id, 'user_id' => $userId],
                [
                    'name' => $adAccount['name'] ?? "Pinterest Ad Account {$id}",
                    'username' => $adAccount['owner']['username'] ?? null,
                    'account_type' => 'ad_account',
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $tokens['refresh_token'],
                    'expires_at' => $tokens['expires_at'],
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'has_ads_permission' => true,
                    'metadata' => array_filter([
                        'currency' => $adAccount['currency'] ?? null,
                        'country' => $adAccount['country'] ?? null,
                        'permissions' => $adAccount['permissions'] ?? null,
                        'owner' => $adAccount['owner']['username'] ?? null,
                    ]),
                ]
            );
            $account->syncAdDetails(array_filter([
                'currency' => $adAccount['currency'] ?? null,
                'timezone' => $adAccount['time_zone'] ?? null,
                'business_id' => $adAccount['owner']['id'] ?? null,
            ]));
            $assetIds[] = $account->id;
        }

        if (! $assetIds) {
            return redirect()->route('admin.ads.dashboard')->with('error', __('pinterest_builder.connect.none'));
        }

        ConnectionRecorder::record($userId, 'pinterest', PinterestDriver::ADS, null, [
            'provider_app' => adminSetting('ads.pinterest.client_id') ? 'ads.pinterest' : 'posts.pinterest',
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at'],
            'refresh_expires_at' => $tokens['refresh_expires_at'],
            'granted_scopes' => $grantedScopes,
        ], $assetIds);

        return redirect()->route(HubReturn::route('admin.ads.dashboard'))
            ->with('success', trans_choice('pinterest_builder.connect.connected', count($assetIds), ['count' => count($assetIds)]));
    }

    /** The legacy create form isn't offered for Pinterest: the builder is. */
    public function store($platform, $request)
    {
        return ['success' => false, 'error' => __('pinterest_builder.server.use_builder')];
    }

    public function update($platform, $id, $request)
    {
        return ['success' => false, 'error' => __('pinterest_builder.server.use_builder')];
    }

    /** The campaign's ad account (the seller's own row), or the selected one. */
    private function api(AdCampaign $campaign): ?PinterestApi
    {
        $account = $campaign->social_account_id
            ? SocialAccount::where('user_id', $campaign->user_id)->where('platform', 'pinterest')->find($campaign->social_account_id)
            : null;

        return $account && $account->has_ads_permission ? new PinterestApi($account, rtrim((string) (PinterestApi::setting('base_url') ?: PinterestApi::DEFAULT_BASE), '/') . '/')
            : PinterestApi::forUser((int) $campaign->user_id);
    }

    /** Pause or activate a campaign on Pinterest (PATCH campaigns, batch of one). */
    public function updateStatus($id, $status)
    {
        $campaign = AdCampaign::where('platform', 'pinterest')->findOrFail($id);
        $status = $status === 'ACTIVE' ? 'ACTIVE' : 'PAUSED';
        $api = $this->api($campaign);
        if (! $api) {
            return ['success' => false, 'error' => __('pinterest_builder.server.connect_first')];
        }

        try {
            PinterestApi::firstItem($api->patch('ad_accounts/' . $api->adAccountId() . '/campaigns', [[
                'id' => (string) $campaign->ad_campaign_id,
                'status' => $status,
            ]]), 'campaign');
        } catch (PinterestApiException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $campaign->update(['status' => $status === 'ACTIVE']);

        return ['success' => true, 'data' => ['status' => strtolower($status)]];
    }

    /**
     * Pinterest has no campaign delete: the campaign is archived there
     * (it stops and leaves the active list), and removed here.
     */
    public function destroy($platform, $id)
    {
        $campaign = AdCampaign::where('platform', 'pinterest')->findOrFail($id);
        $api = $this->api($campaign);
        if (! $api) {
            return ['success' => false, 'error' => __('pinterest_builder.server.connect_first')];
        }

        try {
            PinterestApi::firstItem($api->patch('ad_accounts/' . $api->adAccountId() . '/campaigns', [[
                'id' => (string) $campaign->ad_campaign_id,
                'status' => 'ARCHIVED',
            ]]), 'campaign');
        } catch (PinterestApiException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        Ad::where('platform', 'pinterest')->where('ad_campaign_id', $campaign->id)->delete();
        AdAdGroup::where('platform', 'pinterest')->where('ad_campaign_id', $campaign->id)->delete();
        $campaign->delete();

        return ['success' => true];
    }

    public function syncCampaigns(): array
    {
        $service = PinterestInsightsService::forUser((int) Auth::id());

        return $service ? $service->syncCampaigns() : ['success' => false, 'error' => __('pinterest_builder.server.connect_first')];
    }
}

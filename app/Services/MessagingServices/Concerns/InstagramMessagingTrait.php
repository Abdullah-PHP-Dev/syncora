<?php

namespace App\Services\MessagingServices\Concerns;

use App\Models\Messaging\MessageChannel;
use App\Models\SocialAccount;
use App\Services\Connections\ConnectionRecorder;
use App\Services\Connections\Drivers\MetaDriver;
use App\Support\Connections\GrantedScopes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;

trait InstagramMessagingTrait
{
    protected function verifyInstagramWebhook(Request $request, string $expectedVerifyToken): ?string
    {
        if (
            $request->query('hub_mode') === 'subscribe'
            && hash_equals($expectedVerifyToken, (string) $request->query('hub_verify_token'))
        ) {
            return (string) $request->query('hub_challenge');
        }

        return null;
    }

    protected function verifyInstagramSignature(Request $request, string $appSecret): bool
    {
        $signatureHeader = $request->header('X-Hub-Signature-256', '');

        if (!str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $appSecret);

        return hash_equals($expected, substr($signatureHeader, 7));
    }

    protected function graphApiUrl(string $path): string
    {
        $version = adminSetting('messaging.instagram.graph_version')
            ?: (adminSetting('messaging.meta.graph_version') ?: 'v21.0');

        return "https://graph.facebook.com/{$version}/" . ltrim($path, '/');
    }

    /**
     * Required on every server-side Graph call authenticated via an access
     * token whenever the Meta App has "Require App Secret" enabled (App
     * Dashboard > Settings > Advanced) - without it Graph rejects the call
     * with "API calls from the server require an appsecret_proof
     * argument" regardless of how valid the access token itself is. Same
     * App Secret this trait already uses for the token exchange calls
     * below and for X-Hub-Signature-256 verification (posts.facebook.client_secret).
     */
    protected function metaAppSecretProof(string $accessToken): string
    {
        return hash_hmac('sha256', $accessToken, (string) adminSetting('posts.facebook.client_secret'));
    }

    protected function graphApiCall(string $method, string $path, array $params, string $accessToken)
    {
        $headers = ['Authorization' => "Bearer {$accessToken}"];
        $url = $this->graphApiUrl($path);

        // Ensure access_token exists in params for Meta POST endpoints
        if (!isset($params['access_token'])) {
            $params['access_token'] = $accessToken;
        }
        $params['appsecret_proof'] = $this->metaAppSecretProof($accessToken);

        $response = match (strtoupper($method)) {
            'GET'   => $this->apiService->get($url, $headers, $params),
            'POST'  => $this->apiService->post($url, $headers, $params),
            default => ['success' => false, 'data' => null],
        };

        if (!$response['success']) {
            return ['success' => false, 'error' => $response['data']['error']['message'] ?? ($response['data']['message'] ?? 'Graph API request failed.')];
        }

        return ['success' => true, 'data' => $response['data']];
    }

    protected function instagramRedirectUri(): string
    {
        return oauthCallbackUrl('admin.messaging.auth.instagram.callback');
    }

    /**
     * Updated: Facebook Business OAuth URL for Instagram Business Messaging
     */
    public function redirect($state)
    { 
        $version = adminSetting('messaging.meta.graph_version') ?: 'v21.0';

        $url = "https://www.facebook.com/{$version}/dialog/oauth?" . http_build_query([
            'client_id'     => (string) adminSetting('posts.facebook.client_id'),
            'redirect_uri'  => $this->instagramRedirectUri(),
            'state'         => $state,
            'response_type' => 'code',
            'scope'         => 'instagram_basic,instagram_manage_messages,pages_show_list,pages_read_engagement,pages_messaging,pages_manage_metadata',
        ]);

        return Redirect::away($url);
    }

    /**
     * Updated: Code exchange to obtain Page Access Tokens
     */
    public function handleInstagramCallback(string $code): array
    {
        $clientId = adminSetting('posts.facebook.client_id');
        $clientSecret = adminSetting('posts.facebook.client_secret');

        // 1. Exchange short-lived token via graph.facebook.com
        $tokenResponse = $this->apiService->get($this->graphApiUrl('oauth/access_token'), [], [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri'  => $this->instagramRedirectUri(),
            'code'          => $code,
        ]);

        if (!$tokenResponse['success']) {
            return ['success' => false, 'error' => $tokenResponse['data']['error']['message'] ?? 'Failed to exchange token code.'];
        }

        $shortLivedToken = $tokenResponse['data']['access_token'] ?? null;

        // 2. Exchange for 60-day Long-Lived Token
        $longLivedResponse = $this->apiService->get($this->graphApiUrl('oauth/access_token'), [], [
            'grant_type'        => 'fb_exchange_token',
            'client_id'         => $clientId,
            'client_secret'     => $clientSecret,
            'fb_exchange_token' => $shortLivedToken,
        ]);

        $userToken = $longLivedResponse['success'] ? ($longLivedResponse['data']['access_token'] ?? $shortLivedToken) : $shortLivedToken;
        // Only what Meta reports (expires_in, else debug_token) - never a guessed 60 days / 1 hour.
        $expiresAt = app(\App\Services\Tokens\MetaTokenInspector::class)
            ->expiryFrom($longLivedResponse['success'] ? ($longLivedResponse['data']['expires_in'] ?? null) : null, $userToken);

        // Granted (not requested) permissions (docs/connection-hub-design.md §1b).
        $permissionsResponse = $this->apiService->get($this->graphApiUrl('me/permissions'), [], [
            'access_token'    => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken),
        ]);
        $grantedScopes = GrantedScopes::fromMetaPermissions($permissionsResponse['success'] ? $permissionsResponse['data'] : null);

        // 3. Resolve Connected Instagram Business Accounts & Page Tokens
        $pagesResponse = $this->apiService->get($this->graphApiUrl('me/accounts'), [], [
            'access_token'    => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken),
            'fields'          => 'id,name,access_token,instagram_business_account{id,username,profile_picture_url,name}',
        ]);

        if (!$pagesResponse['success'] || empty($pagesResponse['data']['data'])) {
            return ['success' => false, 'error' => 'No connected Instagram Business Accounts found.'];
        }

        $created = 0;
        $assetIds = [];

        foreach ($pagesResponse['data']['data'] as $page) {
            if (!empty($page['instagram_business_account']['id'])
                && \App\Support\Connections\AccountOwnership::allows('instagram', $page['instagram_business_account']['id'], Auth::id(), $page['instagram_business_account']['username'] ?? null)) {
                $ig = $page['instagram_business_account'];
                $pageAccessToken = $page['access_token'];

                $account = SocialAccount::updateOrCreate(
                    ['platform' => 'instagram', 'platform_account_id' => $ig['id'], 'user_id' => Auth::id()],
                    [
                        'name'                     => $ig['name'] ?? $ig['username'] ?? 'Instagram Business',
                        'username'                 => $ig['username'] ?? null,
                        'avatar_url'               => $ig['profile_picture_url'] ?? null,
                        'access_token'             => $pageAccessToken,
                        // Meta issues no refresh tokens (design doc §1c).
                        'refresh_token'            => null,
                        'asset_token'              => $pageAccessToken,
                        'user_token'               => $userToken,
                        'is_token_valid'           => true,
                        ...GrantedScopes::attributes($grantedScopes),
                        'has_messaging_permission' => true,
                    ]
                );

                $channel = MessageChannel::updateOrCreate(
                    ['platform' => 'instagram', 'external_id' => $ig['id']],
                    [
                        'social_account_id' => $account->id,
                        'expires_at'        => $expiresAt,
                        'meta'              => ['auth_type' => 'instagram_business'],
                    ]
                );

                $created++;
                $assetIds[] = $account->id;

                try { $this->syncChannelDetails($channel); } catch (\Throwable $e) {}
                try { $this->subscribeToWebhooks($channel); } catch (\Throwable $e) {}
                try { $this->backfillRecentConversations($channel); } catch (\Throwable $e) {}
            }
        }

        // Same Facebook Login consent as the main Meta connect (design doc §4).
        $me = $this->apiService->get($this->graphApiUrl('me'), [], [
            'access_token'    => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken),
            'fields'          => 'id',
        ]);
        ConnectionRecorder::record((int) Auth::id(), 'meta', MetaDriver::LOGIN, $me['success'] ? ($me['data']['id'] ?? null) : null, [
            'provider_app'   => 'posts.facebook',
            'access_token'   => $userToken,
            'expires_at'     => $expiresAt,
            'granted_scopes' => $grantedScopes,
        ], $assetIds);

        return ['success' => true, 'data' => ['instagram' => $created]];
    }
}
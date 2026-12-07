<?php

namespace App\Services\SocialAuth;

use App\Models\Messaging\MessageChannel;
use App\Models\SocialAccount;
use App\Services\Connections\ConnectionRecorder;
use App\Services\Connections\Drivers\MetaDriver;
use App\Services\Connections\Drivers\GoogleDriver;
use App\Services\GoogleSuite\GoogleSuiteAuth;
use App\Services\Connections\Drivers\LinkedInDriver;
use App\Services\Connections\Drivers\TikTokDriver;
use App\Support\Connections\AccountOwnership;
use App\Support\Connections\ConnectionFlags;
use App\Support\Google\GoogleServices;
use App\Services\GoogleSuite\BusinessProfileService;
use App\Support\Connections\GoogleAdsCustomers;
use App\Support\Connections\GoogleClient;
use App\Support\Connections\GrantedScopes;
use App\Support\Connections\LinkedInAdAccounts;
use App\Support\Connections\MetaAdAccounts;
use App\Services\ApiService;
use App\Services\MessagingServices\FacebookMessengerService;
use App\Services\MessagingServices\InstagramMessengerService;
use App\Services\PostServices\InstagramPostService;
use App\Services\PostServices\LinkedInPostService;
use App\Services\PostServices\MetaPostService;
use App\Services\PostServices\YoutubePostService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;

/**
 * Single combined-consent OAuth flow for the four platforms where it's
 * actually achievable in one app registration: Facebook/Meta, Google,
 * LinkedIn, TikTok. Every other platform (X, Pinterest, Threads, WhatsApp,
 * Snapchat, Telegram, LINE, Teams, Matrix, Discord, Slack, Zalo) keeps its
 * existing separate connect flow in PostAccountController/
 * MessageChannelController/the AdServices classes - those platforms either
 * use bot tokens/static credentials with no OAuth consent screen at all, or
 * (TikTok Ads specifically, see below) a genuinely separate OAuth
 * authorization server from the one used here.
 *
 * Reuses the `posts.{platform}.client_id/client_secret` admin settings as
 * the one app registration for all three capabilities, since that's
 * already the richest/most-used registration for each of these platforms,
 * and Messaging already reuses it for Facebook (see MetaMessagingTrait).
 * Getting real posting+messaging+ads scopes approved on one app is a
 * platform-side app-review step (Meta App Review, LinkedIn's Advertising
 * API + Community Management API products, Google Cloud OAuth
 * verification) - outside what code alone can grant, same as any OAuth
 * scope request.
 */
class SocialAuthService
{
    private const SUPPORTED_PLATFORMS = ['facebook', 'google', 'linkedin', 'tiktok'];

    public function __construct(
        private ApiService $api,
        private MetaPostService $metaPostService,
        private InstagramPostService $instagramPostService,
        private YoutubePostService $youtubePostService,
        private LinkedInPostService $linkedInPostService,
        private FacebookMessengerService $facebookMessengerService,
        private InstagramMessengerService $instagramMessengerService,
    ) {
    }

    public function isSupported(string $platform): bool
    {
        return in_array($platform, self::SUPPORTED_PLATFORMS, true);
    }

    public function redirect(string $platform)
    {
        $state = Str::uuid()->toString();
        session(["social_oauth_state_{$platform}" => $state]);
        // An abandoned Google Suite consent must not claim this callback.
        session()->forget(GoogleSuiteAuth::FLOW_KEY);

        return match ($platform) {
            'facebook' => $this->redirectFacebook($state),
            'google' => $this->redirectGoogle($state),
            'linkedin' => $this->redirectLinkedin($state),
            'tiktok' => $this->redirectTiktok($state),
            default => redirect()->route('admin.posts.create')->with('error', "Unsupported platform: {$platform}"),
        };
    }

    public function callback(string $platform, string $code, ?string $state, ?string $codeVerifier = null, ?string $providerError = null)
    {
        // The Google Suite consent shares this callback URL (no new redirect
        // URI to register) and validates its own state - GoogleSuiteAuth.
        if ($platform === 'google' && session()->pull(GoogleSuiteAuth::FLOW_KEY) === GoogleSuiteAuth::FLOW) {
            return app(GoogleSuiteAuth::class)->callback($code, $state, $providerError);
        }

        $expectedState = session("social_oauth_state_{$platform}");
        session()->forget("social_oauth_state_{$platform}");

        // The provider sent the user back with ?error=... (consent denied,
        // or the app isn't approved for a requested scope) - show its own
        // reason instead of a generic message.
        // LinkedIn: the app isn't approved for an optional scope - start the
        // consent again without it rather than failing the connection.
        if ($providerError && $platform === 'linkedin' && $this->linkedinScopeRefused($providerError)) {
            return $this->redirect('linkedin');
        }

        if ($providerError && $platform === 'linkedin' && str_contains(html_entity_decode($providerError, ENT_QUOTES), 'is not authorized for your application')) {
            Log::warning('LinkedIn posting app is missing a required scope.', ['error' => $providerError]);

            return redirect()->route($this->returnRoute())->with('error', 'LinkedIn connection failed: ' . html_entity_decode($providerError, ENT_QUOTES)
                . '. Content posting needs w_organization_social and rw_organization_admin on the LinkedIn app set in posts.linkedin.client_id - check that app’s Auth tab on linkedin.com/developers.');
        }

        if ($providerError) {
            Log::warning(ucfirst($platform) . ' OAuth returned an error.', ['error' => $providerError]);

            return redirect()->route($this->returnRoute())->with('error', ucfirst($platform) . ' connection failed: ' . $providerError);
        }

        if (!$code || $state !== $expectedState) {
            Log::warning(ucfirst($platform) . ' OAuth callback rejected.', ['has_code' => (bool) $code, 'state_matches' => $state === $expectedState && $state !== null]);

            return redirect()->route($this->returnRoute())->with('error', ucfirst($platform) . ' connection failed or was cancelled.');
        }

        return match ($platform) {
            'facebook' => $this->callbackFacebook($code),
            'google' => $this->callbackGoogle($code),
            'linkedin' => $this->callbackLinkedin($code),
            'tiktok' => $this->callbackTiktok($code, $codeVerifier),
            default => redirect()->route('admin.posts.create')->with('error', "Unsupported platform: {$platform}"),
        };
    }

    private function callbackUrl(string $platform): string
    {
        // TikTok's real registered route has no {platform} wildcard at all
        // (routes/web.php: 'post-accounts/tiktok/callback', named
        // 'post-accounts.tiktok.callback') - it's a literal, TikTok-only
        // path, unlike Facebook/Google/LinkedIn which share the generic
        // {platform} route below. The previous 'admin.post-accounts.callback'
        // name (with a 'platform' parameter) doesn't exist at all - reached
        // this branch, RouteNotFoundException, every single time someone
        // hit /admin/social-accounts/tiktok/redirect.
        if ($platform === 'tiktok') {
            return oauthCallbackUrl('admin.post-accounts.tiktok.callback');
        }

        return oauthCallbackUrl('admin.social-accounts.callback', [
            'platform' => $platform,
        ]);
    }

    /**
     * Required on every Graph API call authenticated via a user/page access
     * token when the Meta App has "Require App Secret" enabled (App
     * Dashboard > Settings > Advanced) - without it Graph rejects the call
     * with "API calls from the server require an appsecret_proof argument"
     * regardless of how valid the access token itself is. This was the real
     * cause of me/accounts and me/adaccounts both silently returning
     * nothing (their failed response's ['data']['data'] ?? [] just resolves
     * to an empty array, so the Facebook/Instagram/ad-account counters all
     * stayed 0 with no visible error in this flow itself).
     */
    private function metaAppSecretProof(string $accessToken, string $appSecret): string
    {
        return hash_hmac('sha256', $accessToken, $appSecret);
    }

    /**
     * Only callbackFacebook() uses this so far - it's the one platform in
     * this class the chats-dashboard Manage Channels modal (Meta
     * Messenger tile) also connects through. Google/LinkedIn/TikTok's own
     * callbacks keep their unconditional admin.posts.create redirects
     * unchanged, since nothing sets social_oauth_return_to before those.
     */
    private function returnRoute(): string
    {
        return match (session()->pull('social_oauth_return_to')) {
            'dashboard' => 'admin.chats.dashboard',
            'hub' => Route::has('admin.connections.index') ? 'admin.connections.index' : 'admin.posts.create',
            default => 'admin.posts.create',
        };
    }

    // =====================================================================
    // Facebook / Instagram - posting + messaging + ads all genuinely share
    // one Graph API OAuth app.
    // =====================================================================

    /**
     * Facebook Login for Business: with a configuration (App Dashboard >
     * Facebook Login for Business > Configurations) the dialog takes its
     * config_id INSTEAD of scope, and the configuration carries the
     * permissions. Until one is configured, the classic scope list - the
     * App Review set in docs/connection-hub-design.md §4.
     */
    private function facebookPermissionParams(): array
    {
        $configId = adminSetting('connections.meta.login_config_id');

        if ($configId) {
            return ['config_id' => $configId];
        }

        return ['scope' => implode(',', [
            'pages_show_list', 'pages_manage_posts', 'pages_read_engagement',
            'pages_manage_metadata', 'pages_read_user_content', 'pages_manage_engagement',
            'pages_messaging', 'read_insights', 'business_management',
            'instagram_basic', 'instagram_content_publish', 'instagram_manage_comments',
            'instagram_manage_insights', 'instagram_manage_messages', 'ads_management', 'ads_read',
            // Ads run as the Page (object_story_spec.page_id in FacebookAdService).
            'pages_manage_ads',
            // Lead Ads → CRM: read instant-form leads (Page "leadgen" webhook, LeadCapture).
            'leads_retrieval',
        ])];
    }

    private function redirectFacebook(string $state)
    {
        $graphVersion = adminSetting('posts.facebook.graph_version') ?: 'v21.0';

        $url = "https://www.facebook.com/{$graphVersion}/dialog/oauth?" . http_build_query([
            'client_id' => adminSetting('posts.facebook.client_id'),
            'redirect_uri' => $this->callbackUrl('facebook'),
            'state' => $state,
            'response_type' => 'code',
        ] + $this->facebookPermissionParams());

        return Redirect::away($url);
    }

    private function callbackFacebook(string $code)
    {
        $baseUrl = adminSetting('posts.facebook.base_url') ?: 'https://graph.facebook.com/v25.0/';
        $clientId = adminSetting('posts.facebook.client_id');
        $clientSecret = adminSetting('posts.facebook.client_secret');

        $tokenResponse = $this->api->get($baseUrl . 'oauth/access_token', [], [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'redirect_uri' => $this->callbackUrl('facebook'),
            'code' => $code,
        ]);

        if (!$tokenResponse['success']) {
            return redirect()->route($this->returnRoute())->with('error', $tokenResponse['data']['error']['message'] ?? 'Failed to exchange code for a Facebook access token.');
        }

        $shortLivedToken = $tokenResponse['data']['access_token'];

        $longLivedResponse = $this->api->get($baseUrl . 'oauth/access_token', [], [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'fb_exchange_token' => $shortLivedToken,
        ]);

        $userToken = $longLivedResponse['success'] ? $longLivedResponse['data']['access_token'] : $shortLivedToken;
        // The user token's real expiry (it gates ad accounts only): Meta's
        // expires_in, else debug_token, else unknown - never a guessed 60 days.
        $inspector = app(\App\Services\Tokens\MetaTokenInspector::class);
        $expiresAt = $inspector->expiryFrom($longLivedResponse['success'] ? ($longLivedResponse['data']['expires_in'] ?? null) : null, $userToken);
        $userId = Auth::id();

        // What the user actually granted (they can untick permissions in the
        // dialog) - stored on every row this consent produced (§1b).
        $permissionsResponse = $this->api->get($baseUrl . 'me/permissions', [], [
            'access_token' => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken, $clientSecret),
        ]);
        $grantedScopes = GrantedScopes::fromMetaPermissions($permissionsResponse['success'] ? $permissionsResponse['data'] : null);

        $pagesConnected = 0;
        $inboxSkipped = 0;
        $instagramConnected = 0;
        $adAccountsConnected = 0;
        $assetIds = [];

        $pagesResponse = $this->api->get($baseUrl . 'me/accounts', [], [
            'access_token' => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken, $clientSecret),
            'fields' => 'id,name,access_token,picture,category,fan_count,followers_count,instagram_business_account{id,username,profile_picture_url,followers_count}',
        ]);

        foreach ($pagesResponse['data']['data'] ?? [] as $page) {
            // Each Page checked on its own: one connected elsewhere doesn't stop the rest.
            if (! AccountOwnership::allows('facebook', $page['id'], $userId, $page['name'] ?? null)) {
                continue;
            }
            // A Page token has its own lifetime (none, when issued from a
            // long-lived user token): ask Meta rather than borrow the user's.
            $pageExpiresAt = $inspector->expiresAt($page['access_token'] ?? null);
            $pageAccount = SocialAccount::updateOrCreate(
                ['platform' => 'facebook', 'platform_account_id' => $page['id'], 'user_id' => $userId],
                [
                    'name' => $page['name'],
                    'avatar_url' => $page['picture']['data']['url'] ?? null,
                    'category' => $page['category'] ?? null,
                    'account_type' => 'page',
                    'followers_count' => $page['followers_count'] ?? null,
                    'likes_count' => $page['fan_count'] ?? null,
                    'access_token' => $page['access_token'],
                    // Meta issues no refresh tokens: the page token is the
                    // asset's own token, the user token is kept for the
                    // connection backfill (design doc §1c).
                    'refresh_token' => null,
                    'asset_token' => $page['access_token'],
                    'user_token' => $userToken,
                    'token_type' => 'page',
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'expires_at' => $pageExpiresAt, // the Page token's own (Meta debug_token), not the user's
                    'has_posting_permission' => true,
                    'has_messaging_permission' => true,
                ]
            );
            $pagesConnected++;
            $assetIds[] = $pageAccount->id;

            $pageChannel = $this->inboxChannel($pageAccount, 'facebook', $page['id'], $inboxSkipped);

            // Each of these is independently failure-tolerant (internally
            // try/caught, logs and returns rather than throwing) - this
            // outer try/catch is a deliberate second safety net so the
            // account/channel above stay saved even if a sync/subscribe/
            // backfill call fails (eg. too small for Insights, or a token
            // missing a scope). Without these, has_posting_permission and
            // has_messaging_permission would be true but comments/DMs would
            // never actually arrive, since Meta only pushes webhook events
            // to Pages that completed the /subscribed_apps opt-in below.
            try {
                $this->metaPostService->subscribeToWebhooks($pageAccount);
            } catch (\Throwable $e) {
                Log::warning('Facebook post webhook subscribe failed after unified connect.', ['account_id' => $pageAccount->id, 'error' => $e->getMessage()]);
            }
            try {
                $this->metaPostService->backfillRecentPosts($pageAccount);
            } catch (\Throwable $e) {
                Log::warning('Facebook post backfill failed after unified connect.', ['account_id' => $pageAccount->id, 'error' => $e->getMessage()]);
            }
            // No channel when the plan's inbox channel limit is reached: posting still works.
            if ($pageChannel) {
                try {
                    $this->facebookMessengerService->syncChannelDetails($pageChannel);
                } catch (\Throwable $e) {
                    Log::warning('Facebook channel details sync failed after unified connect.', ['channel_id' => $pageChannel->id, 'error' => $e->getMessage()]);
                }
                try {
                    $this->facebookMessengerService->subscribeToWebhooks($pageChannel);
                } catch (\Throwable $e) {
                    Log::warning('Facebook channel webhook subscribe failed after unified connect.', ['channel_id' => $pageChannel->id, 'error' => $e->getMessage()]);
                }
                try {
                    $this->facebookMessengerService->backfillRecentConversations($pageChannel);
                } catch (\Throwable $e) {
                    Log::warning('Facebook conversation backfill failed after unified connect.', ['channel_id' => $pageChannel->id, 'error' => $e->getMessage()]);
                }
            }

            if (!empty($page['instagram_business_account']['id'])
                && AccountOwnership::allows('instagram', $page['instagram_business_account']['id'], $userId, isset($page['instagram_business_account']['username']) ? '@'.$page['instagram_business_account']['username'] : null)) {
                $ig = $page['instagram_business_account'];

                $igAccount = SocialAccount::updateOrCreate(
                    ['platform' => 'instagram', 'platform_account_id' => $ig['id'], 'user_id' => $userId],
                    [
                        'name' => $ig['username'] ?? $page['name'],
                        'username' => $ig['username'] ?? null,
                        'avatar_url' => $ig['profile_picture_url'] ?? null,
                        'account_type' => 'business_account',
                        'followers_count' => $ig['followers_count'] ?? null,
                        'access_token' => $page['access_token'],
                        'refresh_token' => null,
                        'asset_token' => $page['access_token'],
                        'user_token' => $userToken,
                        'token_type' => 'page',
                        'is_token_valid' => true,
                        ...GrantedScopes::attributes($grantedScopes),
                        'expires_at' => $pageExpiresAt, // posts with the Page token
                        'has_posting_permission' => true,
                        'has_messaging_permission' => true,
                        'metadata' => ['linked_page_id' => $page['id']],
                    ]
                );
                $instagramConnected++;
                $assetIds[] = $igAccount->id;

                $igChannel = $this->inboxChannel($igAccount, 'instagram', $ig['id'], $inboxSkipped);

                try {
                    $this->instagramPostService->subscribeToWebhooks($igAccount);
                } catch (\Throwable $e) {
                    Log::warning('Instagram post webhook subscribe failed after unified connect.', ['account_id' => $igAccount->id, 'error' => $e->getMessage()]);
                }
                try {
                    $this->instagramPostService->backfillRecentPosts($igAccount);
                } catch (\Throwable $e) {
                    Log::warning('Instagram post backfill failed after unified connect.', ['account_id' => $igAccount->id, 'error' => $e->getMessage()]);
                }
                // No channel when the plan's inbox channel limit is reached: posting still works.
                if ($igChannel) {
                    try {
                        $this->instagramMessengerService->syncChannelDetails($igChannel);
                    } catch (\Throwable $e) {
                        Log::warning('Instagram channel details sync failed after unified connect.', ['channel_id' => $igChannel->id, 'error' => $e->getMessage()]);
                    }
                    try {
                        $this->instagramMessengerService->subscribeToWebhooks($igChannel);
                    } catch (\Throwable $e) {
                        Log::warning('Instagram channel webhook subscribe failed after unified connect.', ['channel_id' => $igChannel->id, 'error' => $e->getMessage()]);
                    }
                    try {
                        $this->instagramMessengerService->backfillRecentConversations($igChannel);
                    } catch (\Throwable $e) {
                        Log::warning('Instagram conversation backfill failed after unified connect.', ['channel_id' => $igChannel->id, 'error' => $e->getMessage()]);
                    }
                }
            }
        }

        $adAccountsResponse = $this->api->get($baseUrl . 'me/adaccounts', [], [
            'access_token' => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken, $clientSecret),
            'fields' => MetaAdAccounts::FIELDS,
        ]);

        // Only active Business ad accounts in good standing (MetaAdAccounts);
        // personal, disabled and closed ones are skipped and reported.
        $skippedAdAccounts = [];

        foreach ($adAccountsResponse['data']['data'] ?? [] as $adAccount) {
            $bareId = MetaAdAccounts::bareId($adAccount);

            if ($reason = MetaAdAccounts::exclusionReason($adAccount)) {
                $skippedAdAccounts[$reason] = ($skippedAdAccounts[$reason] ?? 0) + 1;

                // Saved by an earlier connect: stop offering it to Ads and the Hub
                // (kept, not deleted - campaigns may still point at it).
                SocialAccount::where(['platform' => 'facebook', 'user_id' => $userId, 'account_type' => 'ad_account'])
                    ->whereIn('platform_account_id', [$bareId, 'act_' . $bareId])
                    ->update(['has_ads_permission' => false, 'social_connection_id' => null]);

                continue;
            }

            // The Ads API builds act_{accountId} from the bare id; rows saved
            // as "act_..." by older connects are updated in place.
            if (! AccountOwnership::allows('facebook', $bareId, $userId, $adAccount['name'] ?? null)) {
                continue;
            }
            $fbAdAccount = SocialAccount::where(['platform' => 'facebook', 'user_id' => $userId])
                ->whereIn('platform_account_id', [$bareId, 'act_' . $bareId])
                ->first() ?? new SocialAccount(['platform' => 'facebook', 'user_id' => $userId]);

            $fbAdAccount->fill(
                [
                    'platform_account_id' => $bareId,
                    'name' => $adAccount['name'] ?? 'Facebook Ad Account',
                    'account_type' => 'ad_account',
                    'access_token' => $userToken,
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'expires_at' => $expiresAt,
                    'has_ads_permission' => true,
                    'metadata' => [
                        'currency' => $adAccount['currency'] ?? null,
                        'business_id' => $adAccount['business']['id'] ?? null,
                    ],
                ]
            )->save();
            $fbAdAccount->syncAdDetails([
                'currency' => $adAccount['currency'] ?? null,
                'business_id' => $adAccount['business']['id'] ?? null,
                'account_status' => (string) ($adAccount['account_status'] ?? null),
            ]);
            $adAccountsConnected++;
            $assetIds[] = $fbAdAccount->id;
        }

        // The consent itself, for the Connection Hub (design doc §2): Meta
        // user id as the provider account, the user token, granted scopes.
        $me = $this->api->get($baseUrl . 'me', [], [
            'access_token' => $userToken,
            'appsecret_proof' => $this->metaAppSecretProof($userToken, $clientSecret),
            'fields' => 'id',
        ]);
        ConnectionRecorder::record($userId, 'meta', MetaDriver::LOGIN, $me['success'] ? ($me['data']['id'] ?? null) : null, [
            'provider_app' => 'posts.facebook',
            'access_token' => $userToken,
            'expires_at' => $expiresAt,
            'granted_scopes' => $grantedScopes,
        ], $assetIds);

        return redirect()->route($this->returnRoute())->with(
            'success',
            trim("Connected {$pagesConnected} Facebook Page(s), {$instagramConnected} Instagram account(s), and {$adAccountsConnected} ad account(s). " . MetaAdAccounts::skippedSummary($skippedAdAccounts)
                . ($inboxSkipped ? ' ' . trans_choice('package_access.inbox_channels_skipped', $inboxSkipped, ['count' => $inboxSkipped]) : ''))
        );
    }

    // =====================================================================
    // Google - YouTube + Google Business Profile (posting) + Google Ads,
    // all standard Google OAuth 2.0 scopes on one client.
    // =====================================================================

    private function redirectGoogle(string $state)
    {
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            // Chosen by the google.oauth_client flag (design doc §5).
            'client_id' => GoogleClient::credentials()['client_id'],
            'redirect_uri' => $this->callbackUrl('google'),
            'response_type' => 'code',
            'access_type' => 'offline',
            // select_account: connecting a second Google account must offer the account chooser.
            'prompt' => 'consent select_account',
            // Incremental authorization: a later consent keeps earlier grants.
            'include_granted_scopes' => 'true',
            // Scopes come from config/google_services.php: only the services
            // picked in the Hub (plus openid/email to identify the Google
            // account), or the full verified set when none was picked. Every
            // scope must be on the OAuth consent screen in Google Cloud.
            // Not requested: youtube.force-ssl (YouTube comment replies) -
            // it isn't on the verified consent screen.
            'scope' => implode(' ', GoogleServices::scopesFor(GoogleDriver::OAUTH, GoogleServices::pullRequest())),
            'state' => $state,
        ]);

        return Redirect::away($url);
    }

    private function callbackGoogle(string $code)
    {
        $tokenResponse = $this->api->post('https://oauth2.googleapis.com/token', [], [
            'code' => $code,
            'client_id' => GoogleClient::credentials()['client_id'],
            'client_secret' => GoogleClient::credentials()['client_secret'],
            'redirect_uri' => $this->callbackUrl('google'),
            'grant_type' => 'authorization_code',
        ], 'form');

        if (!$tokenResponse['success']) {
            return redirect()->route($this->returnRoute())->with('error', $tokenResponse['data']['error_description'] ?? 'Failed to exchange code for a Google access token.');
        }

        $token = $tokenResponse['data'];
        $accessToken = $token['access_token'];
        $refreshToken = $token['refresh_token'] ?? null;
        $expiresAt = Carbon::now()->addSeconds($token['expires_in'] ?? 3600);
        $userId = Auth::id();
        $grantedScopes = GrantedScopes::fromTokenResponse($token);

        $assetIds = [];
        $youtubeConnected = $this->connectYoutubeChannels($accessToken, $refreshToken, $expiresAt, $userId, $grantedScopes, $assetIds);
        $skippedCustomers = [];
        $adAccountsConnected = $this->connectGoogleAdsCustomers($accessToken, $refreshToken, $expiresAt, $userId, $grantedScopes, $assetIds, $skippedCustomers);
        $locationsConnected = $this->connectBusinessLocations($accessToken, $refreshToken, $expiresAt, $userId, $grantedScopes, $assetIds);

        // The consent itself, for the Connection Hub (design doc §5).
        // Which Google account granted this (ID token from the openid/email
        // scopes): one connection per Google account, so a second account
        // never overwrites the first one's tokens.
        $identity = GoogleServices::idTokenClaims($token['id_token'] ?? null);

        ConnectionRecorder::record($userId, 'google', GoogleDriver::OAUTH, $identity['sub'] ?? null, [
            ...(isset($identity['email']) ? ['provider_account_label' => $identity['email']] : []),
            'provider_app' => GoogleClient::current(),
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => $expiresAt,
            'granted_scopes' => $grantedScopes,
        ], $assetIds);

        return redirect()->route($this->returnRoute())->with(
            'success',
            trim("Connected {$youtubeConnected} YouTube channel(s) and {$adAccountsConnected} Google Ads account(s)"
                . ($locationsConnected !== null ? " and {$locationsConnected} Business Profile location(s)" : '')
                . '. ' . GoogleAdsCustomers::skippedSummary($skippedCustomers))
        );
    }

    /**
     * Google Business Profile locations, once business.manage is granted
     * (flag google.business_profile). Each location becomes a 'google'
     * SocialAccount of type 'location' with its Business Profile account id
     * in metadata.parent_account_id - what GooglePostService (local posts,
     * review replies) and the Google Suite Business Profile screen read.
     *
     * @return int|null  locations imported, or null when Business Profile isn't part of this sign-in
     */
    private function connectBusinessLocations(string $accessToken, ?string $refreshToken, Carbon $expiresAt, int $userId, ?array $grantedScopes = null, array &$assetIds = []): ?int
    {
        if (! ConnectionFlags::on('google.business_profile')
            || ! in_array('https://www.googleapis.com/auth/business.manage', $grantedScopes ?? [], true)) {
            return null;
        }

        $headers = ['Authorization' => 'Bearer ' . $accessToken];
        $connected = 0;
        $accountsToken = null;

        do {
            $accounts = $this->api->get('https://mybusinessaccountmanagement.googleapis.com/v1/accounts', $headers, array_filter(['pageSize' => 20, 'pageToken' => $accountsToken]));
            if (! ($accounts['success'] ?? false)) {
                \Log::warning('Business Profile: listing accounts failed', ['status' => $accounts['status'] ?? null, 'google_status' => $accounts['data']['error']['status'] ?? null]);
                break;
            }

            foreach ($accounts['data']['accounts'] ?? [] as $account) {
                // "accounts/123" -> "123"
                $accountId = basename((string) ($account['name'] ?? ''));
                if ($accountId === '') {
                    continue;
                }

                $locationsToken = null;
                do {
                    $locations = $this->api->get("https://mybusinessbusinessinformation.googleapis.com/v1/accounts/{$accountId}/locations", $headers, array_filter([
                        'readMask' => 'name,title,storefrontAddress,websiteUri,metadata',
                        'pageSize' => 100,
                        'pageToken' => $locationsToken,
                    ]));
                    if (! ($locations['success'] ?? false)) {
                        \Log::warning('Business Profile: listing locations failed', ['account' => $accountId, 'status' => $locations['status'] ?? null, 'google_status' => $locations['data']['error']['status'] ?? null]);
                        break;
                    }

                    foreach ($locations['data']['locations'] ?? [] as $location) {
                        $locationAccount = BusinessProfileService::saveLocation($userId, [
                            'access_token' => $accessToken, 'refresh_token' => $refreshToken,
                            'expires_at' => $expiresAt, 'granted_scopes' => $grantedScopes,
                        ], $account, $location);
                        if ($locationAccount) {
                            $connected++;
                            $assetIds[] = $locationAccount->id;
                        }
                    }

                    $locationsToken = $locations['data']['nextPageToken'] ?? null;
                } while ($locationsToken);
            }

            $accountsToken = $accounts['data']['nextPageToken'] ?? null;
        } while ($accountsToken);

        return $connected;
    }

    private function connectYoutubeChannels(string $accessToken, ?string $refreshToken, Carbon $expiresAt, int $userId, ?array $grantedScopes = null, array &$assetIds = []): int
    {
        $response = $this->api->get('https://www.googleapis.com/youtube/v3/channels', [
            'Authorization' => 'Bearer ' . $accessToken,
        ], ['part' => 'snippet,statistics', 'mine' => 'true']);

        $connected = 0;

        foreach ($response['data']['items'] ?? [] as $channel) {
            if (! AccountOwnership::allows('youtube', $channel['id'], $userId, $channel['snippet']['title'] ?? null)) {
                continue;
            }
            $channelAccount = SocialAccount::updateOrCreate(
                ['platform' => 'youtube', 'platform_account_id' => $channel['id'], 'user_id' => $userId],
                [
                    'name' => $channel['snippet']['title'] ?? 'YouTube Channel',
                    'avatar_url' => $channel['snippet']['thumbnails']['default']['url'] ?? null,
                    'account_type' => 'channel',
                    'subscribers_count' => $channel['statistics']['subscriberCount'] ?? null,
                    'views_count' => $channel['statistics']['viewCount'] ?? null,
                    'media_count' => $channel['statistics']['videoCount'] ?? null,
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'expires_at' => $expiresAt,
                    'has_posting_permission' => true,
                ]
            );
            $connected++;
            $assetIds[] = $channelAccount->id;

            // WebSub (PubSubHubbub) subscription for new-upload push
            // notifications, and a one-time pull of recent videos/comments -
            // without this the channel row exists but YoutubeWebhookController
            // never receives anything for it.
            try {
                $this->youtubePostService->subscribeToWebhooks($channelAccount);
            } catch (\Throwable $e) {
                Log::warning('YouTube webhook subscribe failed after unified connect.', ['account_id' => $channelAccount->id, 'error' => $e->getMessage()]);
            }
            try {
                $this->youtubePostService->backfillRecentPosts($channelAccount);
            } catch (\Throwable $e) {
                Log::warning('YouTube video backfill failed after unified connect.', ['account_id' => $channelAccount->id, 'error' => $e->getMessage()]);
            }
        }

        return $connected;
    }

    /**
     * Requires ads.google.developer_token (a Google Ads MCC credential,
     * independent of which OAuth client minted the token) to already be
     * configured - without it every customer lookup below 401s, the same
     * prerequisite GoogleAdsApiTrait's own ads-only connect flow has.
     */
    private function connectGoogleAdsCustomers(string $accessToken, ?string $refreshToken, Carbon $expiresAt, int $userId, ?array $grantedScopes = null, array &$assetIds = [], array &$skipped = []): int
    {
        $base = adminSetting('ads.google.base_url') ?: 'https://googleads.googleapis.com/v24/';
        // Developer token no longer required (sunset 2026-09-09) - see GoogleClient::adsHeaders().
        $headers = GoogleClient::adsHeaders($accessToken);

        $listResponse = $this->api->get($base . 'customers:listAccessibleCustomers', $headers);

        if (!$listResponse['success']) {
            Log::warning('Google Ads listAccessibleCustomers failed during unified connect.', [
                'body' => $listResponse['body'] ?? ($listResponse['error'] ?? null),
            ]);

            return 0;
        }

        $connected = 0;

        foreach ($listResponse['data']['resourceNames'] ?? [] as $resourceName) {
            if (!preg_match('#customers/(\d+)#', $resourceName, $matches)) {
                continue;
            }

            $customerId = $matches[1];
            $detail = [];
            $detailResponse = $this->api->post(
                $base . 'customers/' . $customerId . '/googleAds:search',
                $headers,
                ['query' => GoogleAdsCustomers::QUERY]
            );

            if ($detailResponse['success']) {
                $detail = $detailResponse['data']['results'][0]['customer'] ?? [];
            }

            // Enabled client accounts only (GoogleAdsCustomers); skipped ones
            // saved by an earlier connect stop being offered to Ads / the Hub.
            if ($reason = GoogleAdsCustomers::exclusionReason($detail)) {
                $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                SocialAccount::where(['platform' => 'google', 'platform_account_id' => $customerId, 'user_id' => $userId])
                    ->update(['has_ads_permission' => false, 'social_connection_id' => null]);

                continue;
            }
            if (! AccountOwnership::allows('google', $customerId, $userId, $detail['descriptiveName'] ?? null)) {
                continue;
            }

            $googleAdAccount = SocialAccount::updateOrCreate(
                ['platform' => 'google', 'platform_account_id' => $customerId, 'user_id' => $userId],
                [
                    'name' => $detail['descriptiveName'] ?? "Google Ads Customer {$customerId}",
                    // Google Ads customers have no logo; the person's own
                    // profile photo made ad accounts look like personal
                    // profiles - the Google logo is shown instead.
                    'avatar_url' => null,
                    'account_type' => 'ad_account',
                    'access_token' => $accessToken,
                    'refresh_token' => $refreshToken,
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'expires_at' => $expiresAt,
                    'has_ads_permission' => true,
                    'metadata' => ['currency' => $detail['currencyCode'] ?? null],
                ]
            );
            $googleAdAccount->syncAdDetails([
                'currency' => $detail['currencyCode'] ?? null,
            ]);
            $connected++;
            $assetIds[] = $googleAdAccount->id;
        }

        return $connected;
    }

    // =====================================================================
    // LinkedIn - posting (organizations) + ads (sponsored ad accounts), one
    // OAuth app when it's approved for both the Community Management API
    // and Advertising API products.
    // =====================================================================

    /**
     * LinkedIn content posting runs on its own LinkedIn app (posts.linkedin.*,
     * Community Management API); ads run on another (ads.linkedin.*,
     * Advertising API - LinkedinAdService). LinkedIn grants the _feed scopes
     * only to a Community Management app, and that product can't share an app
     * with others, so the two consents never mix.
     *
     * Matched to the posting app's approved scopes (its Auth tab, checked
     * 2026-11-27: r_basicprofile, w_member_social(_feed),
     * w_organization_social(_feed), r_organization_social(_feed),
     * r_organization_followers, rw_organization_admin, r_member_*Analytics,
     * r_1st_connections_size). LinkedIn rejects the whole consent if any
     * requested scope isn't on that list - r_organization_admin is not (the
     * Community Management API grants rw_organization_admin instead).
     *
     * Required - no Page connection without them:
     * - w_organization_social: publish, edit and delete as the Page (Posts API)
     * - rw_organization_admin: the Pages the member administers
     *   (organizationAcls), their names (organizations/{id}), post statistics
     *   (impressions, clicks) and the social-action webhook
     * Optional - dropped automatically if an app isn't approved for one
     * (linkedinScopeRefused()):
     * - r_organization_social: post counts (socialActions summary)
     * - r_organization_social_feed: list a post's comments (otherwise
     *   "Not enough permissions to access: partnerApiSocialActions.GET_ALL")
     * - w_organization_social_feed: reply and react as the Page
     * - r_organization_followers: the Page's follower data
     * Posting is as the Page only, so no member scopes (w_member_social,
     * r_basicprofile) are asked.
     */
    public const LINKEDIN_REQUIRED_SCOPES = ['w_organization_social', 'rw_organization_admin'];

    public const LINKEDIN_OPTIONAL_SCOPES = [
        'r_organization_social', 'r_organization_social_feed', 'w_organization_social_feed', 'r_organization_followers',
    ];

    public const LINKEDIN_SCOPES = [...self::LINKEDIN_REQUIRED_SCOPES, ...self::LINKEDIN_OPTIONAL_SCOPES];

    /** Settings key prefix of the scopes a LinkedIn app turned out not to be approved for. */
    public const LINKEDIN_REFUSED_SCOPES = 'posts.linkedin.refused_scopes';

    /**
     * Refusals are remembered per LinkedIn app (client id): what one app
     * refused says nothing about the next - switching posts.linkedin.client_id
     * to another app must not keep its scopes out.
     */
    public static function linkedinRefusedKey(): string
    {
        return self::LINKEDIN_REFUSED_SCOPES . '.' . preg_replace('/[^A-Za-z0-9]/', '', (string) adminSetting('posts.linkedin.client_id'));
    }

    /** @return string[] */
    public static function linkedinScopes(): array
    {
        $configured = trim((string) adminSetting('posts.linkedin.scopes'));
        $scopes = $configured !== '' ? preg_split('/[\s,]+/', $configured) : self::LINKEDIN_SCOPES;
        $refused = array_filter(explode(',', (string) adminSetting(self::linkedinRefusedKey())));

        return array_values(array_diff(array_filter($scopes), $refused));
    }

    /**
     * A connected Page's inbox channel, or null when the plan's "Inbox
     * channels" capacity is full (InboxChannelLimits). The account stays
     * connected for posting; its inbox flag is cleared so nothing counts on
     * it receiving messages, and the caller tells the seller.
     */
    private function inboxChannel(SocialAccount $account, string $platform, string $externalId, int &$skipped): ?MessageChannel
    {
        try {
            return MessageChannel::updateOrCreate(['platform' => $platform, 'external_id' => $externalId], ['social_account_id' => $account->id]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $skipped++;
            $account->forceFill(['has_messaging_permission' => false])->save();

            return null;
        }
    }

    private function redirectLinkedin(string $state)
    {
        $url = 'https://www.linkedin.com/oauth/v2/authorization?' . http_build_query([
            'response_type' => 'code',
            'client_id' => adminSetting('posts.linkedin.client_id'),
            'redirect_uri' => $this->callbackUrl('linkedin'),
            'state' => $state,
            'scope' => implode(' ', self::linkedinScopes()),
        ], '', '&', PHP_QUERY_RFC3986);

        return Redirect::away($url);
    }

    /**
     * LinkedIn refused the consent because the app isn't approved for a
     * scope: 'Scope "r_organization_social_feed" is not authorized for your
     * application'. Remember it, so this and every later connect asks only
     * for what the app has. Returns the scopes newly learned ([] if this
     * isn't that error, or nothing new was learned - no redirect loop).
     *
     * @return string[]
     */
    private function linkedinScopeRefused(string $error): array
    {
        $decoded = html_entity_decode($error, ENT_QUOTES);
        if (! str_contains($decoded, 'unauthorized_scope') && ! str_contains($decoded, 'is not authorized for your application')) {
            return [];
        }
        preg_match_all('/[Ss]cope\s*["\'“”]?([a-z_]+)["\'“”]?\s*is not authorized/', $decoded, $m);
        $refused = array_filter(explode(',', (string) adminSetting(self::linkedinRefusedKey())));
        // Required scopes are never dropped - without them there's no connection.
        $new = array_values(array_diff(array_intersect($m[1], self::LINKEDIN_OPTIONAL_SCOPES), $refused));
        if ($new) {
            \App\Support\Settings::set(self::linkedinRefusedKey(), implode(',', array_merge($refused, $new)));
            Log::info('LinkedIn app is not approved for scopes; connecting without them.', ['scopes' => $new]);
        }

        return $new;
    }

    private function callbackLinkedin(string $code)
    {
        $tokenResponse = $this->api->post('https://www.linkedin.com/oauth/v2/accessToken', [], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => adminSetting('posts.linkedin.client_id'),
            'client_secret' => adminSetting('posts.linkedin.client_secret'),
            'redirect_uri' => $this->callbackUrl('linkedin'),
        ], 'form');
        
        if (!$tokenResponse['success']) {
            Log::warning('LinkedIn token exchange failed.', ['status' => $tokenResponse['status'] ?? null, 'body' => $tokenResponse['data'] ?? ($tokenResponse['error'] ?? null)]);

            return redirect()->route($this->returnRoute())->with('error', $tokenResponse['data']['error_description'] ?? 'Failed to exchange code for a LinkedIn access token.');
        }

        $token = $tokenResponse['data'];
        $accessToken = $token['access_token'];
        $grantedScopes = GrantedScopes::fromTokenResponse($token);
        // Only what LinkedIn reports - never a guessed 60 days.
        $expiresAt = is_numeric($token['expires_in'] ?? null) ? Carbon::now()->addSeconds((int) $token['expires_in']) : null;
        $assetIds = [];
        $userId = Auth::id();
        $baseUrl = adminSetting('posts.linkedin.base_url') ?: 'https://api.linkedin.com/rest/';
        $headers = [
            'Authorization' => 'Bearer ' . $accessToken,
            // Must be an ACTIVE LinkedIn API version (they're retired about a
            // year after release, after which every call is rejected). Was
            // hard-coded to 202401 - long retired - so organizationAcls
            // failed and no posting account was ever saved. Same version
            // as LinkedInPostService / LinkedinAdService.
            'LinkedIn-Version' => adminSetting('posts.linkedin.version') ?: '202606',
            'X-Restli-Protocol-Version' => '2.0.0',
        ];

        $orgsConnected = 0;
        $adAccountsConnected = 0;

        $aclsResponse = $this->api->get($baseUrl . 'organizationAcls', $headers, [
            'q' => 'roleAssignee',
            'role' => 'ADMINISTRATOR',
        ]);

        // A failed call used to resolve to "no elements" and report
        // "Connected 0" with nothing logged - keep LinkedIn's reason.
        $aclsError = null;
        if (!$aclsResponse['success']) {
            $aclsError = $aclsResponse['data']['message'] ?? $aclsResponse['error'] ?? ('HTTP ' . ($aclsResponse['status'] ?? '?'));
            Log::warning('LinkedIn organizationAcls failed - no Company Pages could be read.', [
                'status' => $aclsResponse['status'] ?? null,
                'body'   => $aclsResponse['data'] ?? ($aclsResponse['error'] ?? null),
            ]);
        }

        foreach ($aclsResponse['data']['elements'] ?? [] as $acl) {
            $orgUrn = $acl['organization'] ?? null;

            if (!$orgUrn || !preg_match('#urn:li:organization:(\d+)#', $orgUrn, $matches)) {
                continue;
            }

            $orgId = $matches[1];
            $orgResponse = $this->api->get($baseUrl . 'organizations/' . $orgId, $headers);
            $org = $orgResponse['success'] ? $orgResponse['data'] : [];

            if (! AccountOwnership::allows('linkedin', $orgId, $userId, $org['localizedName'] ?? null)) {
                continue;
            }
            $orgAccount = SocialAccount::updateOrCreate(
                ['platform' => 'linkedin', 'platform_account_id' => $orgId, 'user_id' => $userId],
                [
                    'name' => $org['localizedName'] ?? 'LinkedIn Organization',
                    'username' => $org['vanityName'] ?? null,
                    'account_type' => 'organization',
                    'access_token' => $accessToken,
                    // LinkedInPostService refreshes the 60-day token from this; keep the old one if none was issued.
                    ...(! empty($token['refresh_token']) ? ['refresh_token' => $token['refresh_token']] : []),
                    'is_token_valid' => true,
                    ...GrantedScopes::attributes($grantedScopes),
                    'expires_at' => $expiresAt,
                    'has_posting_permission' => true,
                ]
            );
            $orgsConnected++;
            $assetIds[] = $orgAccount->id;

            // subscribeToWebhooks() subscribes the Page to LinkedIn's social
            // action notifications when posts.linkedin.developer_app_id is set
            // (and records why not otherwise); backfillRecentPosts() pulls in
            // the Page's existing posts and comments.
            try {
                $this->linkedInPostService->subscribeToWebhooks($orgAccount);
            } catch (\Throwable $e) {
                Log::warning('LinkedIn webhook subscribe failed after unified connect.', ['account_id' => $orgAccount->id, 'error' => $e->getMessage()]);
            }
            try {
                $this->linkedInPostService->backfillRecentPosts($orgAccount);
            } catch (\Throwable $e) {
                Log::warning('LinkedIn post backfill failed after unified connect.', ['account_id' => $orgAccount->id, 'error' => $e->getMessage()]);
            }
        }

        // Ad accounts come from the separate LinkedIn Ads connection
        // (LinkedinAdService, ads.linkedin.* app) - never from this posting
        // token, which isn't valid for the Advertising API. Only when one app
        // carries both products (flag linkedin.single_app) are they read here.
        $skippedLinkedinAds = [];
        if (ConnectionFlags::on('linkedin.single_app')) {
            $adAccountsResponse = $this->api->get($baseUrl . 'adAccountUsers', $headers, [
                'q' => 'authenticatedUser',
            ]);
            $skippedLinkedinAds = [];

            foreach ($adAccountsResponse['data']['elements'] ?? [] as $entry) {
                $accountUrn = $entry['account'] ?? null;

                if (!$accountUrn || !preg_match('#urn:li:sponsoredAccount:(\d+)#', $accountUrn, $matches)) {
                    continue;
                }

                $accountId = $matches[1];
                $accountResponse = $this->api->get($baseUrl . 'adAccounts/' . $accountId, $headers);
                $account = $accountResponse['success'] ? $accountResponse['data'] : [];

                // Active Company Page ad accounts you manage only
                // (LinkedInAdAccounts); ones saved earlier stop being offered.
                if ($reason = LinkedInAdAccounts::exclusionReason($account, $entry['role'] ?? null)) {
                    $skippedLinkedinAds[$reason] = ($skippedLinkedinAds[$reason] ?? 0) + 1;
                    SocialAccount::where(['platform' => 'linkedin', 'platform_account_id' => $accountId, 'user_id' => $userId, 'account_type' => 'ad_account'])
                        ->update(['has_ads_permission' => false, 'social_connection_id' => null]);

                    continue;
                }

                if (! AccountOwnership::allows('linkedin', $accountId, $userId, $account['name'] ?? null)) {
                    continue;
                }
                $linkedinAdAccount = SocialAccount::updateOrCreate(
                    ['platform' => 'linkedin', 'platform_account_id' => $accountId, 'user_id' => $userId],
                    [
                        'name' => $account['name'] ?? "LinkedIn Ad Account {$accountId}",
                        'account_type' => 'ad_account',
                        'access_token' => $accessToken,
                        ...(! empty($token['refresh_token']) ? ['refresh_token' => $token['refresh_token']] : []),
                        'is_token_valid' => true,
                        ...GrantedScopes::attributes($grantedScopes),
                        'expires_at' => $expiresAt,
                        'has_ads_permission' => true,
                        // profile_id: the Company Page sponsored posts are authored as.
                        'metadata' => array_filter(['currency' => $account['currency'] ?? null, 'profile_id' => LinkedInAdAccounts::organizationId($account)]),
                    ]
                );
                $linkedinAdAccount->syncAdDetails([
                    'currency' => $account['currency'] ?? null,
                ]);
                $adAccountsConnected++;
                $assetIds[] = $linkedinAdAccount->id;
            }

            if (!$adAccountsResponse['success']) {
                Log::info('LinkedIn adAccountUsers not available for this token.', ['status' => $adAccountsResponse['status'] ?? null]);
            }
        }

        if ($orgsConnected === 0 && $adAccountsConnected === 0) {
            return redirect()->route($this->returnRoute())->with('error', $aclsError
                ? "LinkedIn didn't return your Company Pages ({$aclsError}). Check the app has the Community Management API product approved, then try again."
                : 'No LinkedIn Company Pages found. Posting works for Pages where your LinkedIn user is a Super admin / Content admin - add yourself as an admin of the Page on LinkedIn, then connect again.');
        }

        // The consent, for the Connection Hub (LinkedIn refresh tokens keep a
        // fixed lifetime: refresh_token_expires_in).
        if ($assetIds) {
            ConnectionRecorder::record($userId, 'linkedin', LinkedInDriver::PAGES, null, [
                'provider_app' => 'posts.linkedin',
                'access_token' => $accessToken,
                'refresh_token' => $token['refresh_token'] ?? null,
                'expires_at' => $expiresAt,
                'refresh_expires_at' => isset($token['refresh_token_expires_in']) ? Carbon::now()->addSeconds($token['refresh_token_expires_in']) : null,
                'granted_scopes' => $grantedScopes,
            ], $assetIds);
        }

        return redirect()->route($this->returnRoute())->with(
            'success',
            ConnectionFlags::on('linkedin.single_app')
                ? trim("Connected {$orgsConnected} LinkedIn Organization(s) and {$adAccountsConnected} ad account(s). " . LinkedInAdAccounts::skippedSummary($skippedLinkedinAds))
                : "Connected {$orgsConnected} LinkedIn Organization(s) for posting. Connect LinkedIn Ads separately to manage ad accounts."
        );
    }

    // =====================================================================
    // TikTok - posting only. TikTok's Marketing API (ads) is a genuinely
    // separate OAuth authorization server (ads.tiktok.com/marketing_api/
    // auth, its own token endpoint, its own advertiser_ids response shape)
    // from the Login Kit used for posting (www.tiktok.com/v2/auth/
    // authorize) - there is no combined-scope consent screen TikTok
    // offers between the two, so TikTok Ads keeps its own separate connect
    // flow in AdController/TiktokAdService, now targeting SocialAccount
    // like every other platform, but never through this unified redirect.
    // =====================================================================

    private function redirectTiktok(string $state)
    {
        $codeVerifier = bin2hex(random_bytes(32));
        session(['social_tiktok_code_verifier' => $codeVerifier]);

        $url = 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
            'client_key' => adminSetting('posts.tiktok.client_id'),
            'response_type' => 'code',
            // video.list: the account's existing videos and their counts
            // (TiktokPostService::backfillRecentPosts / syncEngagement).
            'scope' => 'user.info.basic,video.upload,video.publish,user.info.profile,user.info.stats,video.list',
            'redirect_uri' => $this->callbackUrl('tiktok'),
            'disable_auto_auth' => 1,
            'state' => $state,
            'code_challenge' => hash('sha256', $codeVerifier),
            'code_challenge_method' => 'S256',
        ]);

        return Redirect::away($url);
    }

    private function callbackTiktok(string $code, ?string $codeVerifier)
    {
        $codeVerifier ??= session('social_tiktok_code_verifier');
        session()->forget('social_tiktok_code_verifier');

        if (!$codeVerifier) {
            return redirect()->route($this->returnRoute())->with('error', 'Missing PKCE code verifier - please restart the connection flow.');
        }

        $tokenResponse = $this->api->post('https://open.tiktokapis.com/v2/oauth/token/', [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ], [
            'client_key' => adminSetting('posts.tiktok.client_id'),
            'client_secret' => adminSetting('posts.tiktok.client_secret'),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->callbackUrl('tiktok'),
            'code_verifier' => $codeVerifier,
        ], 'form');

        if (!$tokenResponse['success'] || !empty($tokenResponse['data']['error'])) {
            return redirect()->route($this->returnRoute())->with('error', $tokenResponse['data']['error_description'] ?? 'Failed to exchange code for a TikTok access token.');
        }

        $token = $tokenResponse['data'];
        $grantedScopes = GrantedScopes::fromTokenResponse($token);

        $profileResponse = $this->api->get('https://open.tiktokapis.com/v2/user/info/', [
            'Authorization' => 'Bearer ' . $token['access_token'],
        ], ['fields' => 'open_id,display_name,avatar_url,profile_deep_link,username,bio_description,follower_count,following_count,likes_count,video_count']);

        $profile = $profileResponse['success'] ? ($profileResponse['data']['data']['user'] ?? []) : [];

        $account = SocialAccount::updateOrCreate(
            ['platform' => 'tiktok', 'platform_account_id' => $token['open_id'], 'user_id' => Auth::id()],
            [
                'name' => $profile['display_name'] ?? 'TikTok Account',
                'username' => $profile['username'] ?? null,
                'avatar_url' => $profile['avatar_url'] ?? null,
                'account_type' => 'profile',
                'followers_count' => $profile['follower_count'] ?? null,
                'likes_count' => $profile['likes_count'] ?? null,
                'following_count' => $profile['following_count'] ?? null,
                'media_count' => $profile['video_count'] ?? null,
                'access_token' => $token['access_token'],
                'refresh_token' => $token['refresh_token'] ?? null,
                'is_token_valid' => true,
                ...GrantedScopes::attributes($grantedScopes),
                'expires_at' => Carbon::now()->addSeconds($token['expires_in'] ?? 86400),
                'has_posting_permission' => true,
                'metadata' => [
                    'description' => $profile['bio_description'] ?? null,
                    'account_url' => $profile['profile_deep_link'] ?? null,
                ],
            ]
        );

        // Login Kit refresh tokens last refresh_expires_in (TikTok for Developers).
        ConnectionRecorder::record((int) Auth::id(), 'tiktok', TikTokDriver::LOGIN_KIT, $token['open_id'], [
            'provider_app' => 'posts.tiktok',
            'access_token' => $token['access_token'],
            'refresh_token' => $token['refresh_token'] ?? null,
            'expires_at' => Carbon::now()->addSeconds($token['expires_in'] ?? 86400),
            'refresh_expires_at' => isset($token['refresh_expires_in']) ? Carbon::now()->addSeconds($token['refresh_expires_in']) : null,
            'granted_scopes' => $grantedScopes,
        ], [$account->id]);

        // Latest videos with their likes/comments/shares/views - best
        // effort: the account is connected even if TikTok refuses this
        // (eg. video.list not approved for the app yet).
        $imported = 0;
        try {
            $imported = app(\App\Services\PostServices\TiktokPostService::class)->backfillRecentPosts($account, 5);
        } catch (\Throwable $e) {
            Log::warning('TikTok video import failed after connect.', ['account_id' => $account->id, 'error' => $e->getMessage()]);
        }

        return redirect()->route($this->returnRoute())->with('success', 'TikTok account connected.' . ($imported ? " Imported your latest {$imported} video(s)." : ''));
    }
}

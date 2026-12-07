<?php

namespace Tests\Feature\Connections;

use App\Jobs\Connections\RefreshSocialAccountToken;
use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\Connections\Drivers\LinkedInDriver;
use App\Services\Connections\Drivers\MetaDriver;
use App\Services\Connections\Drivers\TikTokDriver;
use App\Services\Connections\Drivers\XDriver;
use App\Services\Tokens\ConnectionHealth;
use App\Services\Tokens\OAuthTokenManager;
use App\Services\Tokens\RefreshResult;
use App\Support\Settings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * OAuth token lifecycle (docs/token-lifecycle-audit.md). Every provider
 * call is faked; no real tokens.
 */
class TokenRefreshTest extends TestCase
{
    use CreatesConnectionTables;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        Http::preventStrayRequests();
        foreach (['posts.x', 'posts.pinterest', 'posts.linkedin', 'posts.tiktok', 'ads.tiktok', 'ads.snapchat', 'posts.google'] as $app) {
            Settings::set($app.'.client_id', 'id-'.$app);
            Settings::set($app.'.client_secret', 'secret-'.$app);
        }
        $this->user = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
    }

    private function tokens(): OAuthTokenManager
    {
        return app(OAuthTokenManager::class);
    }

    /** @return array{0: SocialConnection, 1: SocialAccount} */
    private function consent(string $platform, string $step, array $asset = [], array $connection = [], ?User $owner = null): array
    {
        $owner ??= $this->user;
        $conn = SocialConnection::create(array_merge([
            'user_id' => $owner->id, 'platform' => explode('.', $step)[0], 'step' => $step, 'provider_account_id' => uniqid(),
            'status' => SocialConnection::ACTIVE, 'last_checked_at' => now(),
        ], $connection));
        $account = SocialAccount::create(array_merge([
            'user_id' => $owner->id, 'platform' => $platform, 'platform_account_id' => uniqid(), 'name' => $platform,
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh', 'expires_at' => now()->subMinute(),
            'is_token_valid' => true, 'social_connection_id' => $conn->id,
        ], $asset));

        return [$conn->fresh(), $account->fresh()];
    }

    // 1. Normal access token expiration -> refreshed on demand, saved everywhere
    public function test_expired_access_token_is_refreshed_on_demand_and_saved_to_asset_and_connection(): void
    {
        [$conn, $account] = $this->consent('x', XDriver::OAUTH2);
        Http::fake(['api.x.com/2/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 7200])]);

        $result = $this->tokens()->ensureFresh($account);

        $this->assertSame(RefreshResult::REFRESHED, $result->status);
        $this->assertSame('new-access', $account->access_token); // model reloaded
        $conn->refresh();
        $this->assertSame('new-access', $conn->access_token);
        $this->assertSame('new-refresh', $conn->refresh_token);
        $this->assertNotNull($conn->last_refreshed_at);
        $this->assertSame(0, $conn->refresh_failures);
        $this->assertTrue($account->expires_at->between(now()->addMinutes(119), now()->addMinutes(121)));
        Http::assertSent(fn (HttpRequest $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'old-refresh'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('id-posts.x:secret-posts.x')));
    }

    public function test_a_valid_token_is_not_refreshed(): void
    {
        [, $account] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->addHour()]);
        Http::fake();

        $this->assertSame(RefreshResult::NOT_NEEDED, $this->tokens()->ensureFresh($account)->status);
        Http::assertNothingSent();
    }

    // 2. Successful automatic (scheduled) refresh
    public function test_scheduler_renews_a_threads_token_twenty_days_before_it_lapses(): void
    {
        [$conn] = $this->consent('threads', 'threads.login', ['refresh_token' => null, 'expires_at' => now()->addDays(10)]);
        [, $fresh] = $this->consent('threads', 'threads.login', ['refresh_token' => null, 'expires_at' => now()->addDays(55), 'access_token' => 'young']);
        Http::fake(['graph.threads.net/refresh_access_token*' => Http::response(['access_token' => 'renewed', 'token_type' => 'bearer', 'expires_in' => 5184000])]);

        $this->artisan('connections:refresh-tokens', ['--sync' => true])->assertSuccessful();

        $conn->refresh();
        $this->assertSame('renewed', $conn->access_token);
        $this->assertTrue($conn->expires_at->gt(now()->addDays(59)));
        $this->assertSame('renewed', $conn->assets()->first()->access_token);
        $this->assertSame('young', $fresh->fresh()->access_token); // 55 days left: not due
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'grant_type=th_refresh_token'));
    }

    public function test_dry_run_and_queue_modes_do_not_call_providers(): void
    {
        Queue::fake();
        $this->consent('threads', 'threads.login', ['refresh_token' => null, 'expires_at' => now()->addDays(10)]);
        Http::fake();

        $this->artisan('connections:refresh-tokens', ['--dry-run' => true])->assertSuccessful();
        Queue::assertNothingPushed();

        $this->artisan('connections:refresh-tokens')->assertSuccessful();
        Queue::assertPushed(RefreshSocialAccountToken::class, 1);
        Http::assertNothingSent();
    }

    // 3. Rotating refresh token
    public function test_rotated_refresh_token_is_saved_and_used_next_time(): void
    {
        [$conn, $account] = $this->consent('pinterest', 'pinterest.login');
        Http::fakeSequence('api.pinterest.com/*')
            ->push(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 2592000, 'refresh_token_expires_in' => 31536000])
            ->push(['access_token' => 'a3', 'refresh_token' => 'r3', 'expires_in' => 2592000]);

        $this->tokens()->forceRefresh($account);
        $this->assertSame('r2', $account->fresh()->refresh_token);
        $this->assertSame('r2', $conn->fresh()->refresh_token);
        $this->assertTrue($account->fresh()->refresh_expires_at->gt(now()->addDays(364)));

        $this->tokens()->forceRefresh($account->fresh());
        $this->assertSame('r3', $account->fresh()->refresh_token);
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]['refresh_token'])->all();
        $this->assertSame(['old-refresh', 'r2'], $sent);
    }

    public function test_siblings_sharing_the_token_get_the_new_one_but_other_workspaces_never(): void
    {
        [$conn, $first] = $this->consent('snapchat', 'snapchat.marketing');
        $sibling = SocialAccount::create(['user_id' => $this->user->id, 'platform' => 'snapchat', 'platform_account_id' => 'ad-2', 'name' => 'Ad 2',
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh', 'social_connection_id' => $conn->id, 'is_token_valid' => true]);
        $other = User::create(['name' => 'Other', 'email' => 'o@example.com', 'password' => bcrypt('x')]);
        [, $foreign] = $this->consent('snapchat', 'snapchat.marketing', ['platform_account_id' => 'ad-x'], [], $other);
        Http::fake(['accounts.snapchat.com/*' => Http::response(['access_token' => 'snap-new', 'refresh_token' => 'snap-r2', 'expires_in' => 1800])]);

        $this->tokens()->ensureFresh($first);

        $this->assertSame('snap-new', $sibling->fresh()->access_token);
        $this->assertSame('snap-r2', $sibling->fresh()->refresh_token);
        $this->assertSame('old-refresh', $foreign->fresh()->refresh_token); // tenant isolation
    }

    // 4. Invalid refresh token
    public function test_rejected_refresh_marks_reconnect_needed_and_invalidates_assets(): void
    {
        [$conn, $account] = $this->consent('tiktok', TikTokDriver::LOGIN_KIT, ['account_type' => 'profile']);
        Http::fake(['open.tiktokapis.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token is invalid or expired.'])]);

        $result = $this->tokens()->ensureFresh($account);

        $this->assertSame(RefreshResult::REAUTH_REQUIRED, $result->status);
        $this->assertFalse($result->usable());
        $conn->refresh();
        $this->assertSame(SocialConnection::NEEDS_REAUTH, $conn->status);
        $this->assertStringContainsString('invalid_grant', $conn->refresh_error);
        $this->assertFalse($account->fresh()->is_token_valid);
        $this->assertSame(ConnectionHealth::REAUTHORIZATION_REQUIRED, app(ConnectionHealth::class)->state($conn));
    }

    // 5. Revoked user permissions
    public function test_removed_app_access_is_recorded_as_revoked(): void
    {
        [$conn, $account] = $this->consent('threads', 'threads.login', ['refresh_token' => null, 'expires_at' => now()->addMinutes(2)]);
        Http::fake(['graph.threads.net/*' => Http::response(['error' => ['message' => 'Error validating access token: The user has not authorized application.', 'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 458]], 400)]);

        $this->assertSame(RefreshResult::REVOKED, $this->tokens()->ensureFresh($account)->status);
        $this->assertSame(SocialConnection::REVOKED, $conn->fresh()->status);
        $this->assertSame(ConnectionHealth::PERMISSION_REVOKED, app(ConnectionHealth::class)->state($conn->fresh()));
    }

    // 6. Expired refresh token
    public function test_expired_refresh_token_requires_reauthorization(): void
    {
        [$conn, $account] = $this->consent('linkedin', LinkedInDriver::PAGES, [], ['provider_app' => 'posts.linkedin']);
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => 'invalid_grant', 'error_description' => 'The provided authorization grant or refresh token is invalid, expired or revoked.'], 400)]);

        $this->assertSame(RefreshResult::REAUTH_REQUIRED, $this->tokens()->ensureFresh($account)->status);
        $this->assertSame(SocialConnection::NEEDS_REAUTH, $conn->fresh()->status);
        Http::assertSent(fn (HttpRequest $r) => $r['client_id'] === 'id-posts.linkedin');
    }

    public function test_a_lapsed_60_day_token_needs_reauthorization_without_calling_the_provider(): void
    {
        [$conn, $account] = $this->consent('threads', 'threads.login', ['refresh_token' => null, 'expires_at' => now()->subDay()]);
        Http::fake();

        $this->assertSame(RefreshResult::REAUTH_REQUIRED, $this->tokens()->ensureFresh($account)->status);
        $this->assertSame(SocialConnection::NEEDS_REAUTH, $conn->fresh()->status);
        Http::assertNothingSent();
    }

    // 7. Concurrent refresh requests
    public function test_a_refresh_waits_for_another_worker_and_reuses_its_token(): void
    {
        [$conn, $account] = $this->consent('x', XDriver::OAUTH2);
        Http::fake(['api.x.com/*' => Http::response(['access_token' => 'won', 'refresh_token' => 'r-won', 'expires_in' => 7200])]);

        // Two workers loaded the same expired row; the first refreshes...
        $stale = SocialAccount::find($account->id);
        $this->tokens()->ensureFresh($account);
        // ...the second, after the lock, sees the new token and does not spend the rotated refresh token again.
        $second = $this->tokens()->ensureFresh($stale);

        $this->assertSame(RefreshResult::NOT_NEEDED, $second->status);
        $this->assertSame('won', $stale->access_token);
        Http::assertSentCount(1);
    }

    public function test_no_refresh_while_another_holds_the_lock(): void
    {
        config(['token_refresh.lock_wait' => 1]);
        [$conn, $account] = $this->consent('x', XDriver::OAUTH2);
        Http::fake();
        $lock = Cache::lock('oauth-token:c'.$conn->id, 30);
        $this->assertTrue($lock->get());

        $result = $this->tokens()->ensureFresh($account);

        $this->assertSame(RefreshResult::FAILED, $result->status);
        Http::assertNothingSent();
        $lock->release();
    }

    // 8. API request failing due to expired credentials -> refresh once, retry once
    public function test_401_triggers_one_refresh_and_one_retry(): void
    {
        [, $account] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->addHour()]);
        Http::fake([
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'retry-token', 'refresh_token' => 'r2', 'expires_in' => 7200]),
            'api.x.com/2/users/me' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer retry-token')
                ? Http::response(['data' => ['id' => '1']]) : Http::response(['title' => 'Unauthorized'], 401),
        ]);

        $response = $this->tokens()->withFreshToken($account, fn (string $token) => Http::withToken($token)->get('https://api.x.com/2/users/me'));

        $this->assertSame(200, $response->status());
        Http::assertSentCount(3); // 401, refresh, retry
    }

    // 9. Existing customers with tokens but no refresh tokens
    public function test_tokens_without_a_refresh_token_keep_working_untouched(): void
    {
        [$li, $org] = $this->consent('linkedin', LinkedInDriver::PAGES, ['refresh_token' => null, 'account_type' => 'organization', 'expires_at' => now()->addMinutes(3)]);
        [$meta, $page] = $this->consent('facebook', MetaDriver::LOGIN, ['refresh_token' => null, 'account_type' => 'page', 'token_type' => 'page', 'asset_token' => 'page-token', 'expires_at' => now()->subDay()]);
        Http::fake();

        $this->assertTrue($this->tokens()->ensureFresh($org)->usable());
        $this->assertTrue($this->tokens()->ensureFresh($page)->usable());
        $this->artisan('connections:refresh-tokens', ['--sync' => true])->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(SocialConnection::ACTIVE, $li->fresh()->status);
        $this->assertSame(SocialConnection::ACTIVE, $meta->fresh()->status);
        $this->assertFalse($this->tokens()->automatic($org, $li));
    }

    // 10. Existing connections remain functional; outages never blame the customer
    public function test_outage_keeps_the_connection_and_backs_off(): void
    {
        [$conn, $account] = $this->consent('google', 'google.oauth', ['account_type' => 'channel', 'platform' => 'youtube'], ['provider_app' => 'posts.google', 'last_refreshed_at' => now()->subDays(100)]);
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'backend_error'], 503)]);

        $this->artisan('connections:refresh-tokens', ['--sync' => true])->assertSuccessful();
        $conn->refresh();
        $this->assertSame(SocialConnection::ACTIVE, $conn->status);
        $this->assertSame(1, $conn->refresh_failures);
        $this->assertTrue($account->fresh()->is_token_valid);
        $this->assertSame(ConnectionHealth::REFRESH_FAILED, app(ConnectionHealth::class)->state($conn));

        // Next run within the backoff window: no call.
        $this->artisan('connections:refresh-tokens', ['--sync' => true])->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_our_own_bad_client_secret_does_not_ask_customers_to_reconnect(): void
    {
        [$conn, $account] = $this->consent('x', XDriver::OAUTH2);
        Http::fake(['api.x.com/*' => Http::response(['error' => 'unauthorized_client', 'error_description' => 'Missing valid authorization header'], 401)]);

        $this->assertSame(RefreshResult::FAILED, $this->tokens()->ensureFresh($account)->status);
        $this->assertSame(SocialConnection::ACTIVE, $conn->fresh()->status);
    }

    public function test_x_ads_oauth1_and_recently_refreshed_google_are_left_alone(): void
    {
        [$xads] = $this->consent('x', XDriver::ADS, ['refresh_token' => null, 'expires_at' => null]);
        [$google] = $this->consent('google', 'google.oauth', ['platform' => 'youtube', 'expires_at' => now()->subHour()], ['last_refreshed_at' => now()->subDays(3)]);
        Http::fake();

        $this->artisan('connections:refresh-tokens', ['--sync' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_successful_refresh_clears_an_earlier_failure(): void
    {
        [$conn, $account] = $this->consent('x', XDriver::OAUTH2, [], ['status' => SocialConnection::ERROR, 'refresh_failures' => 2, 'refresh_error' => 'HTTP 503', 'last_error' => 'HTTP 503']);
        Http::fake(['api.x.com/*' => Http::response(['access_token' => 'ok', 'refresh_token' => 'r', 'expires_in' => 7200])]);

        $this->tokens()->ensureFresh($account);

        $conn->refresh();
        $this->assertSame(SocialConnection::ACTIVE, $conn->status);
        $this->assertSame(0, $conn->refresh_failures);
        $this->assertNull($conn->last_error);
    }

    public function test_tokens_never_reach_logs_or_the_hub_payload(): void
    {
        [$conn, $account] = $this->consent('tiktok', TikTokDriver::LOGIN_KIT, ['account_type' => 'profile']);
        Http::fake(['open.tiktokapis.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'bad token old-refresh-'.str_repeat('x', 40)])]);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = json_encode([$message->message, $message->context]);
        });

        $this->tokens()->ensureFresh($account);
        $health = json_encode(app(ConnectionHealth::class)->present($conn->fresh()));

        foreach ([...$logged, $health, (string) $conn->fresh()->refresh_error] as $text) {
            $this->assertStringNotContainsString('old-access', $text);
            $this->assertStringNotContainsString(str_repeat('x', 40), $text);
        }
        $this->assertNotEmpty($logged);
    }
}

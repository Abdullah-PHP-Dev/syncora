<?php

namespace Tests\Feature\Connections;

use App\Jobs\Connections\RefreshSocialAccountToken;
use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\AdServices\FacebookAdService;
use App\Services\Connections\ConnectionService;
use App\Services\Connections\Drivers\MetaDriver;
use App\Services\Connections\Drivers\XDriver;
use App\Services\Tokens\MetaTokenInspector;
use App\Services\Tokens\OAuthTokenManager;
use App\Services\Tokens\RefreshResult;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Round-2 decisions (docs/token-lifecycle-audit.md): Facebook Page / Ads
 * separation (D1), no invented expiries (D3), refresh frequency (AR1) and
 * rollout controls (AR2). Every provider call is faked.
 */
class TokenRolloutTest extends TestCase
{
    use CreatesConnectionTables;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        Http::preventStrayRequests();
        foreach (['posts.x', 'posts.tiktok', 'ads.snapchat', 'posts.facebook', 'ads.facebook'] as $app) {
            Settings::set($app.'.client_id', 'id-'.$app);
            Settings::set($app.'.client_secret', 'secret-'.$app);
        }
        $this->user = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
    }

    private function consent(string $platform, string $step, array $asset = [], array $connection = [], ?User $owner = null): array
    {
        $owner ??= $this->user;
        $conn = SocialConnection::create(array_merge([
            'user_id' => $owner->id, 'platform' => explode('.', $step)[0], 'step' => $step, 'provider_account_id' => uniqid(),
            'status' => SocialConnection::ACTIVE, 'last_checked_at' => now(), 'access_token' => 'user-token',
        ], $connection));
        $account = SocialAccount::create(array_merge([
            'user_id' => $owner->id, 'platform' => $platform, 'platform_account_id' => uniqid(), 'name' => $platform,
            'access_token' => 'old-access', 'refresh_token' => 'old-refresh', 'expires_at' => now()->subMinute(),
            'is_token_valid' => true, 'social_connection_id' => $conn->id,
        ], $asset));

        return [$conn->fresh(), $account->fresh()];
    }

    private function metaLogin(array $connection = []): array
    {
        [$conn, $page] = $this->consent('facebook', MetaDriver::LOGIN,
            ['account_type' => 'page', 'platform_account_id' => 'page-1', 'asset_token' => 'page-token', 'access_token' => 'page-token', 'refresh_token' => null, 'expires_at' => null],
            $connection + ['platform' => 'meta', 'expires_at' => now()->addDays(40)]);
        $ads = SocialAccount::create(['user_id' => $this->user->id, 'platform' => 'facebook', 'platform_account_id' => 'act_1', 'name' => 'Ads',
            'account_type' => 'ad_account', 'access_token' => 'user-token', 'expires_at' => $conn->expires_at, 'is_token_valid' => true, 'social_connection_id' => $conn->id]);

        return [$conn, $page, $ads];
    }

    // ---- AR2: scheduler gate and rollout limits ----

    public function test_scheduler_runs_the_refresh_only_when_enabled(): void
    {
        $this->artisan('schedule:list')->assertSuccessful(); // boots the console schedule
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'connections:refresh-tokens'));
        $this->assertNotNull($event);

        config(['token_refresh.scheduled_enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
        config(['token_refresh.scheduled_enabled' => true]);
        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_run_is_capped_most_urgent_first_and_spread(): void
    {
        Queue::fake();
        config(['token_refresh.max_per_run' => 2, 'token_refresh.dispatch_spread_seconds' => 300]);
        $old = ['last_refreshed_at' => now()->subDays(100)];
        [$late] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->addDays(3)], $old);
        [$urgent] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->subDays(2)], $old);
        [$middle] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->subDay()], $old);

        $this->artisan('connections:refresh-tokens')->expectsOutputToContain('1 more due')->assertSuccessful();

        $pushed = Queue::pushed(RefreshSocialAccountToken::class);
        $this->assertCount(2, $pushed);
        $this->assertSame([$urgent->id, $middle->id], $pushed->pluck('id')->all());
        $this->assertNotEquals($pushed[0]->delay, $pushed[1]->delay);
        $this->assertNotContains($late->id, $pushed->pluck('id')->all());
    }

    public function test_provider_and_workspace_allowlists_limit_the_run(): void
    {
        Queue::fake();
        $other = User::create(['name' => 'Other', 'email' => 'o@example.com', 'password' => bcrypt('x')]);
        $old = ['last_refreshed_at' => now()->subDays(100)];
        [$mine] = $this->consent('x', XDriver::OAUTH2, [], $old);
        $this->consent('x', XDriver::OAUTH2, [], $old, $other);
        $this->consent('google', 'google.oauth', ['account_type' => 'channel', 'platform' => 'youtube'], $old + ['provider_app' => 'posts.google']);

        config(['token_refresh.providers' => ['x'], 'token_refresh.workspaces' => [$this->user->id]]);
        $this->artisan('connections:refresh-tokens')->assertSuccessful();

        $this->assertSame([$mine->id], Queue::pushed(RefreshSocialAccountToken::class)->pluck('id')->all());
    }

    // ---- AR1: no unnecessary refreshes ----

    public function test_rotating_providers_are_not_refreshed_proactively(): void
    {
        Queue::fake();
        $this->consent('x', XDriver::OAUTH2, [], ['last_refreshed_at' => now()->subDays(30)]);           // < 90-day keep-alive
        $this->consent('tiktok', 'tiktok.login_kit', ['account_type' => 'profile'], ['last_refreshed_at' => now()->subDays(60)]);
        $this->consent('snapchat', 'snapchat.ads', ['account_type' => 'ad_account'], ['last_refreshed_at' => now()->subDays(60)]);

        $this->artisan('connections:refresh-tokens', ['--dry-run' => true])->expectsOutputToContain('No tokens due')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    // ---- D3: never invent an expiry ----

    public function test_refresh_without_expires_in_stores_no_expiry_instead_of_keeping_the_old_one(): void
    {
        [, $account] = $this->consent('x', XDriver::OAUTH2, ['expires_at' => now()->subMinute(), 'refresh_expires_at' => now()->addDays(10)]);
        Http::fake(['api.x.com/2/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh'])]);

        $this->assertSame(RefreshResult::REFRESHED, app(OAuthTokenManager::class)->ensureFresh($account)->status);

        $account->refresh();
        $this->assertSame('new-access', $account->access_token);
        $this->assertNull($account->expires_at);
        $this->assertNull($account->refresh_expires_at); // the old refresh token's date is not carried over
    }

    public function test_meta_expiry_comes_only_from_meta(): void
    {
        Http::fake(['*/debug_token*' => Http::sequence()
            ->push(['data' => ['is_valid' => true, 'expires_at' => 0]])
            ->push(['data' => ['is_valid' => true, 'expires_at' => now()->addDays(55)->getTimestamp()]])
            ->push([], 500)]);
        $inspector = app(MetaTokenInspector::class);

        $this->assertEqualsWithDelta(now()->addSeconds(3600)->getTimestamp(), $inspector->expiryFrom(3600, 'tok')->getTimestamp(), 2);
        $this->assertNull($inspector->expiryFrom(null, 'page-token'));                      // Page token: never expires
        $this->assertEqualsWithDelta(now()->addDays(55)->getTimestamp(), $inspector->expiryFrom(null, 'user-token')->getTimestamp(), 2);
        $this->assertNull($inspector->expiryFrom(null, 'tok'));                             // no answer -> unknown, not 60 days
    }

    public function test_facebook_ads_never_exchanges_tokens_on_use(): void
    {
        $source = file_get_contents(app_path('Services/AdServices/FacebookAdService.php'));
        // Only the one-time short->long exchange in the connect callback.
        $this->assertSame(1, preg_match_all("/'grant_type'\s*=>\s*'fb_exchange_token'/", $source));
        $this->assertStringNotContainsString('fb_exchange_token', file_get_contents(app_path('Support/Ads/MetaAdsGraph.php')));
        $this->assertFalse(method_exists(FacebookAdService::class, 'refreshToken'));
    }

    // ---- D1: Facebook Pages vs Facebook Ads ----

    public function test_lapsed_user_token_keeps_pages_and_stops_ads(): void
    {
        [$conn, $page, $ads] = $this->metaLogin();
        Http::fake([
            '*/me/permissions*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190, 'error_subcode' => 463]], 400),
            '*/page-1*' => Http::response(['id' => 'page-1']),
        ]);

        $conn = app(ConnectionService::class)->validate($conn);

        $this->assertSame(SocialConnection::ACTIVE, $conn->status);
        $this->assertSame(SocialConnection::NEEDS_REAUTH, $conn->adsAuthorizationStatus());
        $this->assertTrue($page->fresh()->is_token_valid);
        $this->assertFalse($ads->fresh()->is_token_valid);

        $service = app(ConnectionService::class);
        $this->assertSame('page-token', $service->tokenFor($page->fresh(), 'posts'));
        $this->assertNull($service->tokenFor($ads->fresh(), 'ads'));
    }

    public function test_removed_app_revokes_pages_and_ads(): void
    {
        [$conn, $page] = $this->metaLogin();
        Http::fake(['*/me/permissions*' => Http::response(['error' => ['message' => 'User has not authorized application', 'code' => 190, 'error_subcode' => 458]], 400)]);

        $conn = app(ConnectionService::class)->validate($conn);

        $this->assertSame(SocialConnection::REVOKED, $conn->status);
        $this->assertNull(app(ConnectionService::class)->tokenFor($page->fresh(), 'posts'));
    }

    public function test_successful_validation_restores_ads(): void
    {
        [$conn] = $this->metaLogin(['ads_authorization_failed_at' => now()->subDay()]);
        Http::fake(['*/me/permissions*' => Http::response(['data' => [['permission' => 'ads_management', 'status' => 'granted']]])]);

        $conn = app(ConnectionService::class)->validate($conn);

        $this->assertNull($conn->ads_authorization_failed_at);
        $this->assertTrue($conn->adsAuthorizationUsable());
    }

    public function test_page_rows_never_inherit_the_user_token_expiry(): void
    {
        [$conn, $page] = $this->metaLogin(['expires_at' => now()->subHour()]); // user token lapsed

        $this->assertSame(SocialConnection::ACTIVE, $conn->timeStatus());
        $this->assertTrue(app(OAuthTokenManager::class)->ensureFresh($page)->usable()); // no exchange, no reconnect
        Http::assertNothingSent();
    }

    // ---- AR2/AR3 operational commands ----

    public function test_probe_refuses_non_test_workspaces(): void
    {
        [$conn] = $this->consent('x', XDriver::OAUTH2);
        config(['token_refresh.probe_workspaces' => []]);

        $this->artisan('connections:token-probe', ['connection' => $conn->id])->expectsOutputToContain('Refused')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_probe_reports_rotation_without_printing_tokens(): void
    {
        [$conn] = $this->consent('x', XDriver::OAUTH2, [], ['access_token' => 'old-access', 'refresh_token' => 'old-refresh']);
        config(['token_refresh.probe_workspaces' => [$this->user->id]]);
        Http::fake([
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 7200]),
            'api.x.com/2/users/me*' => Http::response(['data' => ['id' => '1', 'username' => 'u']]),
            '*' => Http::response(['data' => ['id' => '1']]),
        ]);

        $this->artisan('connections:token-probe', ['connection' => $conn->id])
            ->expectsOutputToContain('Refresh token rotated: yes')
            ->doesntExpectOutputToContain('new-refresh')
            ->doesntExpectOutputToContain('old-refresh');
    }

    public function test_health_report_flags_cross_workspace_links(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'o@example.com', 'password' => bcrypt('x')]);
        [$conn] = $this->consent('x', XDriver::OAUTH2);
        SocialAccount::create(['user_id' => $other->id, 'platform' => 'x', 'platform_account_id' => 'z', 'name' => 'z', 'social_connection_id' => $conn->id]);

        $this->artisan('connections:token-health')
            ->expectsOutputToContain("Assets linked to another workspace's connection: 1")
            ->doesntExpectOutputToContain('old-access')
            ->assertFailed();
    }

    public function test_health_report_passes_on_clean_data(): void
    {
        $this->consent('x', XDriver::OAUTH2);

        $this->artisan('connections:token-health')->expectsOutputToContain('No blocking problems')->assertSuccessful();
    }
}

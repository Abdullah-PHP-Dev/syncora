<?php

namespace Tests\Feature\PinterestAds;

use App\Models\Admin\Ad;
use App\Models\Admin\AdAdGroup;
use App\Models\Admin\AdCampaign;
use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Models\User;
use App\Services\AdServices\PinterestAdService;
use App\Services\AdServices\PinterestInsightsService;
use App\Services\Connections\Drivers\PinterestDriver;
use App\Support\Ads\PinterestApi;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Ads\CreatesAdTables;
use Tests\Feature\Connections\CreatesConnectionTables;
use Tests\TestCase;

/** Pinterest Ads: connecting ad accounts, real reporting numbers, pause/activate and archive - all against a faked API. */
class PinterestAdsTest extends TestCase
{
    use CreatesAdTables;
    use CreatesConnectionTables;

    private const BASE = 'https://api.pinterest.com/v5/';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00', 'UTC'));
        $this->createConnectionTables();
        $this->createSettingsTable();
        $this->createAdTables();
        Settings::set('posts.pinterest.client_id', 'pin-client');
        Settings::set('posts.pinterest.client_secret', 'pin-secret');
        Cache::flush();
        $this->user = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function adAccount(array $metadata = []): SocialAccount
    {
        $account = SocialAccount::create([
            'user_id' => $this->user->id, 'platform' => 'pinterest', 'account_type' => 'ad_account', 'platform_account_id' => '5490001', 'name' => 'Acme Ads',
            'access_token' => 'ads-token', 'refresh_token' => 'ads-refresh', 'expires_at' => now()->addDays(20), 'is_token_valid' => true, 'has_ads_permission' => true,
            'metadata' => $metadata + ['currency' => 'USD'],
        ]);
        $account->syncAdDetails(['currency' => 'USD']);

        return $account;
    }

    public function test_connecting_creates_one_row_per_ad_account_and_never_invents_expiry(): void
    {
        request()->merge(['code' => 'auth-code']);
        Http::fake([
            self::BASE . 'oauth/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'scope' => 'ads:read,ads:write,boards:read', 'token_type' => 'bearer']),
            self::BASE . 'ad_accounts*' => Http::response(['items' => [
                ['id' => '5490001', 'name' => 'Acme Ads', 'currency' => 'USD', 'country' => 'US', 'permissions' => ['ADMIN'], 'owner' => ['username' => 'acme', 'id' => '77']],
                ['id' => '5490002', 'name' => 'Shared Ads', 'currency' => 'EUR', 'country' => 'DE', 'permissions' => ['ANALYST'], 'owner' => ['username' => 'partner']],
            ], 'bookmark' => null]),
        ]);

        app(PinterestAdService::class)->callback('pinterest', null);

        $this->assertSame('Connected 2 Pinterest ad accounts.', session('success'), (string) session('error'));
        $token = collect(Http::recorded())->first(fn ($p) => str_ends_with($p[0]->url(), 'oauth/token'))[0];
        $this->assertSame('authorization_code', $token['grant_type']);
        $this->assertSame('true', $token['continuous_refresh']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'ad_accounts?') && str_contains($r->url(), 'include_shared_accounts=true') && $r->hasHeader('Authorization', 'Bearer new-access'));

        $rows = SocialAccount::where('platform', 'pinterest')->orderBy('platform_account_id')->get();
        $this->assertSame(['5490001', '5490002'], $rows->pluck('platform_account_id')->all());
        $this->assertSame(['new-access', 'new-refresh'], [$rows[0]->access_token, $rows[0]->refresh_token]);
        // Pinterest returned no expires_in: nothing is made up.
        $this->assertNull($rows[0]->expires_at);
        $this->assertSame(['ANALYST'], $rows[1]->metadata['permissions']);
        $this->assertTrue((bool) $rows[0]->has_ads_permission);
        $this->assertFalse((bool) $rows[0]->has_posting_permission);

        $connection = SocialConnection::where('step', PinterestDriver::ADS)->sole();
        $this->assertSame($connection->id, $rows[0]->social_connection_id);
        $this->assertNull($connection->expires_at);
    }

    public function test_a_failed_code_exchange_shows_pinterests_reason(): void
    {
        request()->merge(['code' => 'bad']);
        Http::fake([self::BASE . 'oauth/token' => Http::response(['code' => 1, 'message' => 'Invalid authorization code'], 400)]);

        app(PinterestAdService::class)->callback('pinterest', null);

        $this->assertSame('Invalid authorization code', session('error'));
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_insights_use_real_campaign_analytics_in_account_currency_units(): void
    {
        $account = $this->adAccount();
        $campaign = AdCampaign::forceCreate(['user_id' => $this->user->id, 'social_account_id' => $account->id, 'platform' => 'pinterest', 'ad_campaign_id' => '6100', 'name' => 'Spring', 'objective' => 'CONSIDERATION', 'status' => true]);
        $row = ['SPEND_IN_MICRO_DOLLAR' => 12500000, 'TOTAL_IMPRESSION' => 4000, 'TOTAL_CLICKTHROUGH' => 120, 'OUTBOUND_CLICK_1' => 90, 'TOTAL_IMPRESSION_USER' => 3100, 'TOTAL_CHECKOUT' => 3, 'TOTAL_CHECKOUT_VALUE_IN_MICRO_DOLLAR' => 150000000];
        Http::fake([
            self::BASE . 'ad_accounts/5490001/campaigns/analytics*' => Http::response([$row + ['CAMPAIGN_ID' => '6100']]),
            self::BASE . 'ad_accounts/5490001/analytics*' => Http::response([$row + ['DATE' => '2026-11-18']]),
        ]);

        $result = (new PinterestInsightsService(new PinterestApi($account, self::BASE)))->insights(7);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame(['2026-11-13', '2026-11-19', 'USD'], [$result['since'], $result['until'], $result['currency']]);
        $current = $result['totals']['current'];
        $this->assertEquals(12.5, $current['spend']);
        $this->assertSame('link_click', $current['result_type']);
        $this->assertEquals(120, $result['campaigns'][$campaign->id]['results']);
        $this->assertEquals(4000, $result['campaigns'][$campaign->id]['impressions']);

        $analytics = collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn ($r) => str_contains($r->url(), 'campaigns/analytics'));
        parse_str(parse_url($analytics->url(), PHP_URL_QUERY), $query);
        $this->assertSame(['6100', 'TOTAL', '2026-11-13', '2026-11-19'], [$query['campaign_ids'], $query['granularity'], $query['start_date'], $query['end_date']]);
        $this->assertStringContainsString('SPEND_IN_MICRO_DOLLAR', $query['columns']);

        $this->assertCount(7, $result['details']['daily']);
        $this->assertEquals(3100, $result['details']['account']['reach']);
        $this->assertNull($result['details']['placements']); // not reported: never estimated
    }

    public function test_pause_and_archive_go_to_pinterest_before_anything_changes_here(): void
    {
        $account = $this->adAccount();
        $campaign = AdCampaign::forceCreate(['user_id' => $this->user->id, 'social_account_id' => $account->id, 'platform' => 'pinterest', 'ad_campaign_id' => '6100', 'name' => 'Spring', 'objective' => 'AWARENESS', 'status' => true]);
        AdAdGroup::forceCreate(['user_id' => $this->user->id, 'platform' => 'pinterest', 'ad_campaign_id' => $campaign->id, 'ad_adgroup_id' => '6200', 'name' => 'G']);
        Ad::forceCreate(['user_id' => $this->user->id, 'platform' => 'pinterest', 'ad_campaign_id' => $campaign->id, 'ad_id' => '6300', 'name' => 'A']);
        Http::fake([self::BASE . 'ad_accounts/5490001/campaigns' => Http::sequence()
            ->push(['items' => [['data' => ['id' => '6100', 'status' => 'PAUSED'], 'exceptions' => null]]])
            ->push(['items' => [['data' => null, 'exceptions' => [['code' => 2, 'message' => 'Campaign is locked.']]]]])
            ->push(['items' => [['data' => ['id' => '6100', 'status' => 'ARCHIVED'], 'exceptions' => null]]]),
        ]);
        $service = app(PinterestAdService::class);

        $this->assertTrue($service->updateStatus($campaign->id, 'PAUSED')['success']);
        $this->assertFalse((bool) $campaign->fresh()->status);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r->data() === [['id' => '6100', 'status' => 'PAUSED']]);

        $failed = $service->destroy('pinterest', $campaign->id);
        $this->assertSame(['success' => false, 'error' => 'Campaign is locked.'], $failed);
        $this->assertNotNull($campaign->fresh());

        $this->assertTrue($service->destroy('pinterest', $campaign->id)['success']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r->data() === [['id' => '6100', 'status' => 'ARCHIVED']]);
        $this->assertNull(AdCampaign::find($campaign->id));
        $this->assertSame([0, 0], [AdAdGroup::count(), Ad::count()]);
    }
}

<?php

namespace Tests\Feature\PinterestAds;

use App\Models\Admin\Ad;
use App\Models\Admin\AdAdGroup;
use App\Models\Admin\AdBuilderRun;
use App\Models\Admin\AdCampaign;
use App\Models\Admin\AdCreative;
use App\Models\MediaAsset;
use App\Models\SocialAccount;
use App\Services\AdServices\PinterestCampaignBuilder;
use App\Support\Ads\PinterestApi;
use App\Support\Settings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * PinterestCampaignBuilder against a faked Pinterest API v5: campaign ->
 * ad group -> Pin -> ad -> activate, the payloads (micro-currency, CBO,
 * targeting_spec, image_base64), ownership checks, idempotent replays and
 * resuming after a failed step.
 */
class PinterestCampaignBuilderTest extends TestCase
{
    private const BASE = 'https://api.pinterest.com/v5/';

    private const ACCOUNT = '549755885175';

    private SocialAccount $account;

    private MediaAsset $image;

    private bool $failAd = false;

    private array $roles = ['OWNER'];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([AdCampaign::class, AdAdGroup::class, AdCreative::class, Ad::class, AdBuilderRun::class, SocialAccount::class, MediaAsset::class, \App\Models\User::class] as $model) {
            $instance = new $model();
            Schema::dropIfExists($instance->getTable());
            Schema::create($instance->getTable(), function (Blueprint $table) use ($instance) {
                $table->id();
                foreach (array_unique($instance->getFillable()) as $column) {
                    $table->text($column)->nullable();
                }
                $table->timestamps();
                $table->softDeletes();
            });
        }

        (new \ReflectionProperty(Settings::class, 'requestCache'))->setValue(null, ['posts.pinterest.client_id' => 'cid', 'posts.pinterest.client_secret' => 'csecret']);
        Cache::flush();

        $this->account = SocialAccount::create([
            'user_id' => 7, 'platform' => 'pinterest', 'account_type' => 'ad_account', 'name' => 'Acme Ads', 'platform_account_id' => self::ACCOUNT,
            'access_token' => 'tok', 'refresh_token' => 'ref', 'expires_at' => now()->addDays(10), 'has_ads_permission' => true,
            'metadata' => ['currency' => 'USD'],
        ]);

        Storage::fake('local');
        Storage::disk('local')->put('gallery/coat.jpg', 'jpeg-bytes');
        $this->image = MediaAsset::create(['user_id' => 7, 'type' => 'image', 'disk' => 'local', 'path' => 'gallery/coat.jpg', 'url' => 'https://cdn.test/coat.jpg', 'original_name' => 'coat.jpg', 'extension' => 'jpg', 'mime_type' => 'image/jpeg', 'size' => 1024, 'width' => 1000, 'height' => 1500]);

        $this->fakePinterest();
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Settings::class, 'requestCache'))->setValue(null, null);
        parent::tearDown();
    }

    private function builder(): PinterestCampaignBuilder
    {
        return new PinterestCampaignBuilder(new PinterestApi($this->account, self::BASE));
    }

    private function fakePinterest(): void
    {
        Http::fake(function (HttpRequest $request) {
            $path = substr(strtok($request->url(), '?'), strlen(self::BASE));
            $method = $request->method();
            $acc = 'ad_accounts/' . self::ACCOUNT;

            return match (true) {
                $method === 'GET' && $path === $acc => Http::response(['id' => self::ACCOUNT, 'name' => 'Acme Ads', 'currency' => 'USD', 'country' => 'US', 'time_zone' => 'America/New_York', 'permissions' => $this->roles]),
                $method === 'GET' && $path === 'boards' => Http::response(['items' => [['id' => '7001', 'name' => 'Spring', 'privacy' => 'PUBLIC']], 'bookmark' => null]),
                $method === 'GET' && $path === 'pins' => Http::response(['items' => [
                    ['id' => '8001', 'title' => 'Coat', 'link' => 'https://shop.test/coat', 'media' => ['media_type' => 'image']],
                    ['id' => '8002', 'title' => 'Clip', 'media' => ['media_type' => 'video']],
                ]]),
                $method === 'GET' && $path === "{$acc}/campaigns" => Http::response(['items' => [['id' => '6001', 'name' => 'Old', 'objective_type' => 'AWARENESS', 'status' => 'ACTIVE', 'is_campaign_budget_optimization' => false]], 'bookmark' => null]),
                $method === 'GET' && $path === "{$acc}/audiences" => Http::response(['items' => [['id' => '5001', 'name' => 'Buyers', 'status' => 'READY']], 'bookmark' => null]),
                $method === 'POST' && $path === "{$acc}/campaigns" => Http::response(['items' => [['data' => ['id' => '6100'], 'exceptions' => null]]]),
                $method === 'POST' && $path === "{$acc}/ad_groups" => Http::response(['items' => [['data' => ['id' => '6200'], 'exceptions' => null]]]),
                $method === 'POST' && $path === 'pins' => Http::response(['id' => '8100'], 201),
                $method === 'POST' && $path === "{$acc}/ads" => $this->failAd
                    ? Http::response(['items' => [['data' => null, 'exceptions' => [['code' => 2647, 'message' => 'Destination URL is not allowed.']]]]])
                    : Http::response(['items' => [['data' => ['id' => '6300'], 'exceptions' => null]]]),
                $method === 'PATCH' => Http::response(['items' => [['data' => ['id' => 'x'], 'exceptions' => null]]]),
                default => Http::response(['code' => 404, 'message' => "Unexpected {$method} {$path}"], 404),
            };
        });
    }

    private function input(array $overrides = []): array
    {
        return array_replace_recursive([
            'objective' => 'CONSIDERATION',
            'status' => 'ACTIVE',
            'campaign' => ['mode' => 'new', 'name' => 'Spring launch', 'budget_mode' => 'campaign', 'budget_type' => 'daily', 'budget' => 25.5],
            'adgroup' => [
                'name' => 'US women', 'bid_strategy' => 'AUTOMATIC_BID', 'placement' => 'ALL', 'pacing' => 'STANDARD', 'auto_targeting' => false,
                'start_time' => '2027-01-10T09:00',
                'targeting' => ['countries' => ['us', 'ca'], 'genders' => ['female'], 'min_age' => 25, 'max_age' => 65, 'locales' => ['en'], 'interests' => ['935249274030'], 'apptypes' => ['iphone'], 'audiences' => ['5001']],
            ],
            'ad' => ['source' => 'new', 'board_id' => '7001', 'media_id' => $this->image->id, 'title' => 'Spring coat', 'description' => 'Light and warm', 'link' => 'https://shop.test/coat', 'alt_text' => 'A beige coat'],
        ], $overrides);
    }

    /** @return array<int, string> "METHOD path" of every write */
    private function writes(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->reject(fn ($r) => $r->method() === 'GET')
            ->map(fn ($r) => $r->method() . ' ' . substr(strtok($r->url(), '?'), strlen(self::BASE)))->values()->all();
    }

    private function sent(string $method, string $path): ?HttpRequest
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->first(fn ($r) => $r->method() === $method && substr(strtok($r->url(), '?'), strlen(self::BASE)) === $path);
    }

    public function test_a_new_campaign_is_built_in_order_and_switched_on_last(): void
    {
        $result = $this->builder()->submit($this->input(), 'key-0000000000000001');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $acc = 'ad_accounts/' . self::ACCOUNT;
        $this->assertSame([
            "POST {$acc}/campaigns", "POST {$acc}/ad_groups", 'POST pins', "POST {$acc}/ads",
            "PATCH {$acc}/ads", "PATCH {$acc}/ad_groups", "PATCH {$acc}/campaigns",
        ], $this->writes());

        $campaign = $this->sent('POST', "{$acc}/campaigns")->data()[0];
        $this->assertSame(['CONSIDERATION', 'PAUSED', true, 25500000], [$campaign['objective_type'], $campaign['status'], $campaign['is_campaign_budget_optimization'], $campaign['daily_spend_cap']]);
        $this->assertArrayNotHasKey('lifetime_spend_cap', $campaign);

        $group = $this->sent('POST', "{$acc}/ad_groups")->data()[0];
        $this->assertSame(['6100', 'CBO_ADGROUP', 'CLICKTHROUGH', 'AUTOMATIC_BID', 'PAUSED'], [$group['campaign_id'], $group['budget_type'], $group['billable_event'], $group['bid_strategy_type'], $group['status']]);
        $this->assertArrayNotHasKey('budget_in_micro_currency', $group);
        $this->assertArrayNotHasKey('bid_in_micro_currency', $group);
        $this->assertSame([
            'LOCATION' => ['US', 'CA'], 'GENDER' => ['female'], 'LOCALE' => ['en'], 'INTEREST' => ['935249274030'], 'APPTYPE' => ['iphone'],
            'AUDIENCE_INCLUDE' => ['5001'], 'MINIMUM_AGE' => ['25'], 'MAXIMUM_AGE' => ['65+'],
        ], $group['targeting_spec']);
        // 09:00 in the ad account's zone (New York), not the server's.
        $this->assertSame(\Carbon\Carbon::parse('2027-01-10 09:00', 'America/New_York')->getTimestamp(), $group['start_time']);

        $pinRequest = $this->sent('POST', 'pins');
        $this->assertStringContainsString('ad_account_id=' . self::ACCOUNT, $pinRequest->url());
        $pin = $pinRequest->data();
        $this->assertSame(['7001', 'https://shop.test/coat', 'A beige coat'], [$pin['board_id'], $pin['link'], $pin['alt_text']]);
        $this->assertSame(['source_type' => 'image_base64', 'content_type' => 'image/jpeg', 'data' => base64_encode('jpeg-bytes')], $pin['media_source']);

        $ad = $this->sent('POST', "{$acc}/ads")->data()[0];
        $this->assertSame(['6200', 'REGULAR', '8100', 'PAUSED'], [$ad['ad_group_id'], $ad['creative_type'], $ad['pin_id'], $ad['status']]);

        $this->assertSame('ACTIVE', $result['status']);
        $this->assertSame(1, AdCampaign::where('platform', 'pinterest')->where('ad_campaign_id', '6100')->count());
        $this->assertTrue((bool) AdCampaign::first()->status);
        $this->assertSame(['6200'], AdAdGroup::pluck('ad_adgroup_id')->all());
        $this->assertSame(['6300'], Ad::pluck('ad_id')->all());
    }

    public function test_the_same_key_replays_without_calling_pinterest_again(): void
    {
        $this->builder()->submit($this->input(), 'key-0000000000000002');
        $before = count(Http::recorded());

        $again = $this->builder()->submit($this->input(), 'key-0000000000000002');

        $this->assertTrue($again['success']);
        $this->assertTrue($again['replayed']);
        $this->assertCount($before, Http::recorded());
        $this->assertSame(1, AdCampaign::count());
    }

    public function test_a_failed_ad_resumes_without_recreating_campaign_ad_group_or_pin(): void
    {
        $this->failAd = true;
        $first = $this->builder()->submit($this->input(), 'key-0000000000000003');

        $this->assertFalse($first['success']);
        $this->assertSame('ad', $first['step']);
        $this->assertStringContainsString('Destination URL is not allowed.', $first['message']);
        $this->assertSame(['campaign', 'adgroup', 'pin'], array_column($first['created'], 'type'));

        $this->failAd = false;
        $second = $this->builder()->submit($this->input(), 'key-0000000000000003');

        $this->assertTrue($second['success'], $second['message'] ?? '');
        $writes = $this->writes();
        $acc = 'ad_accounts/' . self::ACCOUNT;
        $this->assertSame(1, count(array_keys($writes, "POST {$acc}/campaigns")));
        $this->assertSame(1, count(array_keys($writes, "POST {$acc}/ad_groups")));
        $this->assertSame(1, count(array_keys($writes, 'POST pins')));
        $this->assertSame(2, count(array_keys($writes, "POST {$acc}/ads")));
    }

    public function test_paused_launch_and_ad_group_budget_with_max_bid(): void
    {
        $result = $this->builder()->submit($this->input([
            'status' => 'PAUSED',
            'campaign' => ['budget_mode' => 'adgroup', 'budget' => null],
            'adgroup' => ['budget_type' => 'daily', 'budget' => 40, 'bid_strategy' => 'MAX_BID', 'bid_amount' => 1.25, 'targeting' => ['min_age' => 18, 'max_age' => 65, 'genders' => ['female', 'male', 'unknown']]],
        ]), 'key-0000000000000004');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $acc = 'ad_accounts/' . self::ACCOUNT;
        $campaign = $this->sent('POST', "{$acc}/campaigns")->data()[0];
        $this->assertFalse($campaign['is_campaign_budget_optimization']);
        $this->assertArrayNotHasKey('daily_spend_cap', $campaign);
        $group = $this->sent('POST', "{$acc}/ad_groups")->data()[0];
        $this->assertSame(['DAILY', 40000000, 'MAX_BID', 1250000], [$group['budget_type'], $group['budget_in_micro_currency'], $group['bid_strategy_type'], $group['bid_in_micro_currency']]);
        // The full age range and every gender = no age or gender targeting.
        $this->assertArrayNotHasKey('MINIMUM_AGE', $group['targeting_spec']);
        $this->assertArrayNotHasKey('GENDER', $group['targeting_spec']);
        $this->assertNotContains('PATCH', array_map(fn ($w) => explode(' ', $w)[0], $this->writes()));
        $this->assertSame('PAUSED', $result['status']);
    }

    public function test_an_existing_pin_in_an_existing_campaign(): void
    {
        $result = $this->builder()->submit($this->input([
            'objective' => 'AWARENESS',
            'campaign' => ['mode' => 'existing', 'id' => '6001'],
            'adgroup' => ['budget' => 30],
            'ad' => ['source' => 'existing', 'pin_id' => '8001', 'board_id' => null, 'media_id' => null, 'link' => null],
        ]), 'key-0000000000000005');

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $acc = 'ad_accounts/' . self::ACCOUNT;
        // No campaign or Pin is created; the reused campaign is not switched on by the builder.
        $this->assertSame(["POST {$acc}/ad_groups", "POST {$acc}/ads", "PATCH {$acc}/ads", "PATCH {$acc}/ad_groups"], $this->writes());
        $this->assertSame('8001', $this->sent('POST', "{$acc}/ads")->data()[0]['pin_id']);
        $this->assertSame('DAILY', $this->sent('POST', "{$acc}/ad_groups")->data()[0]['budget_type']);
    }

    public function test_references_outside_the_ad_account_are_refused_before_anything_is_created(): void
    {
        $cases = [
            'board' => $this->input(['ad' => ['board_id' => '9999']]),
            'pin' => $this->input(['ad' => ['source' => 'existing', 'pin_id' => '1234']]),
            'image pin for video views' => $this->input(['objective' => 'VIDEO_COMPLETION', 'ad' => ['source' => 'existing', 'pin_id' => '8001']]),
            'campaign' => $this->input(['campaign' => ['mode' => 'existing', 'id' => '4040']]),
            'campaign objective' => $this->input(['campaign' => ['mode' => 'existing', 'id' => '6001']]),
            'audience' => $this->input(['adgroup' => ['targeting' => ['audiences' => ['777']]]]),
            'someone else\'s image' => $this->input(['ad' => ['media_id' => MediaAsset::create(['user_id' => 99, 'type' => 'image', 'url' => 'https://cdn.test/x.jpg', 'mime_type' => 'image/jpeg', 'size' => 10])->id]]),
        ];

        foreach ($cases as $label => $input) {
            $result = $this->builder()->submit($input, 'key-' . str_pad((string) crc32($label), 16, '0', STR_PAD_LEFT));
            $this->assertFalse($result['success'], $label);
            $this->assertSame('validation', $result['step'], $label);
        }
        $this->assertSame([], $this->writes());
    }

    public function test_a_read_only_role_cannot_create_campaigns(): void
    {
        $this->roles = ['ANALYST'];

        $result = $this->builder()->submit($this->input(), 'key-0000000000000006');

        $this->assertFalse($result['success']);
        $this->assertSame('validation', $result['step']);
        $this->assertSame([], $this->writes());
    }
}

<?php

namespace Tests\Feature\Packages;

use App\Models\Bundle;
use App\Models\Messaging\MessageChannel;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\MessagingServices\InboxChannelLimits;
use App\Services\SocialAuth\SocialAuthService;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Connections\CreatesConnectionTables;
use Tests\TestCase;

/**
 * Plan QA 2026-11-30: plans deliver what their text promises - the "Inbox
 * channels" capacity (Basic: 3) and the migration that aligned the plans.
 */
class PlanAlignmentTest extends TestCase
{
    use CreatesConnectionTables;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        $this->createMessageChannelsTable();
        Settings::set('posts.facebook.client_id', 'app-1');
        Settings::set('posts.facebook.client_secret', 'app-secret');
        $this->seller = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
        $this->actingAs($this->seller);
    }

    private function channels(int|string|null $limit): void
    {
        $bundle = $this->seller->subscription()->first()->bundle;
        $settings = $bundle->entitlement_settings;
        if ($limit === null) {
            unset($settings['inbox_channels']);
        } else {
            $settings['inbox_channels'] = $limit;
        }
        $bundle->update(['entitlement_settings' => $settings]);
    }

    private function connectTelegram(string $id): MessageChannel
    {
        $account = SocialAccount::updateOrCreate(['platform' => 'telegram', 'platform_account_id' => $id, 'user_id' => $this->seller->id],
            ['name' => 'Bot '.$id, 'access_token' => 't', 'is_token_valid' => true, 'has_messaging_permission' => true]);

        return MessageChannel::updateOrCreate(['platform' => 'telegram', 'external_id' => $id], ['social_account_id' => $account->id]);
    }

    public function test_basic_connects_three_inbox_channels_and_no_more(): void
    {
        $this->channels(3);
        foreach (['1', '2', '3'] as $id) {
            $this->connectTelegram($id);
        }
        $this->assertSame([3, 3], [InboxChannelLimits::used($this->seller), InboxChannelLimits::limit($this->seller)]);

        try {
            $this->connectTelegram('4');
            $this->fail('A fourth channel was connected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('3 inbox channels', collect($e->errors())->flatten()->first());
        }
        // Refused before anything was saved: no half-connected account.
        $this->assertFalse(SocialAccount::where('platform_account_id', '4')->exists());
        $this->assertSame(3, MessageChannel::count());

        // Reconnecting an existing channel never counts again.
        $this->connectTelegram('2');
        $this->assertSame(3, MessageChannel::count());
    }

    public function test_unset_or_unlimited_channels_are_not_limited_and_downgrades_keep_channels(): void
    {
        $this->channels(null);
        foreach (range(1, 5) as $id) {
            $this->connectTelegram((string) $id);
        }
        $this->channels(-1);
        $this->connectTelegram('6');

        // Downgraded to 3 with 6 connected: all 6 stay, a 7th is refused.
        $this->channels(3);
        $this->assertSame(6, MessageChannel::count());
        $this->expectException(ValidationException::class);
        $this->connectTelegram('7');
    }

    public function test_pages_connected_for_posting_past_the_channel_limit_still_post_without_the_inbox(): void
    {
        $this->channels(1);
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'user-token', 'expires_in' => 5183944]),
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => [['permission' => 'pages_manage_posts', 'status' => 'granted'], ['permission' => 'pages_messaging', 'status' => 'granted']]]),
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => [
                ['id' => '111', 'name' => 'Page One', 'access_token' => 'page-token-1'],
                ['id' => '222', 'name' => 'Page Two', 'access_token' => 'page-token-2'],
            ]]),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'fb-user-77']),
            '*' => Http::response([], 404),
        ]);

        session(['social_oauth_state_facebook' => 's1']);
        app(SocialAuthService::class)->callback('facebook', 'code', 's1');

        $pages = SocialAccount::where('platform', 'facebook')->orderBy('platform_account_id')->get();
        $this->assertSame([true, true], $pages->pluck('has_posting_permission')->map(fn ($v) => (bool) $v)->all());
        $this->assertSame([true, false], $pages->pluck('has_messaging_permission')->map(fn ($v) => (bool) $v)->all());
        $this->assertSame(['111'], MessageChannel::pluck('external_id')->all());
        $this->assertStringContainsString('connected for posting only', session('success'));
    }

    public function test_the_alignment_migration_fixes_contradictions_and_leaves_deliberate_choices(): void
    {
        $included = fn () => ['mode' => 'included', 'tier' => 'standard'];
        $plan = fn (string $slug, array $access, array $limits) => Bundle::create(['name_en' => $slug, 'name_ar' => $slug, 'slug' => $slug,
            'access_settings' => $access + array_fill_keys(array_keys(config('package_access.modules')), ['mode' => 'disabled', 'tier' => 'none']),
            'entitlement_settings' => $limits, 'meta' => []]);

        $trial = $plan('trial', ['publishing' => $included()], ['content_categories' => 0]);
        $basic = $plan('basic', ['publishing' => $included()], ['content_categories' => 10, 'comments_replies' => 'Included, with sentiment', 'media_storage_gb' => 10, 'messaging_inbox_access' => '3 channels']);
        $pro = $plan('pro', ['publishing' => $included(), 'email_marketing' => ['mode' => 'addon_required', 'tier' => 'addon']], ['email_marketing_access' => 'Included, with segments', 'messaging_inbox_access' => 'All channels, incl. WhatsApp']);
        // Deliberate choices: comments really not included, publishing off with 0 categories, a channel number already set.
        $lite = $plan('lite', [], ['content_categories' => 0, 'comments_replies' => 'Not available', 'media_storage_gb' => 0, 'messaging_inbox_access' => '3 channels', 'inbox_channels' => 5]);

        $migration = require database_path('migrations/2026_11_30_120000_align_plans_with_advertised_features.php');
        $migration->up();
        $migration->up(); // re-runnable

        $mode = fn (Bundle $b, string $m) => $b->fresh()->access_settings[$m]['mode'];
        $this->assertSame(1, $trial->fresh()->entitlement_settings['content_categories']);
        $this->assertSame(['included', 'included', 3], [$mode($basic, 'comments'), $mode($basic, 'media'), $basic->fresh()->entitlement_settings['inbox_channels']]);
        $this->assertSame(['included', -1], [$mode($pro, 'email_marketing'), $pro->fresh()->entitlement_settings['inbox_channels']]);
        $this->assertSame([0, 'disabled', 'disabled', 5], [$lite->fresh()->entitlement_settings['content_categories'], $mode($lite, 'comments'), $mode($lite, 'media'), $lite->fresh()->entitlement_settings['inbox_channels']]);

        // Recorded for the admin, once per changed plan.
        $this->assertSame(3, DB::table('package_changes')->whereIn('entity_id', [$trial->id, $basic->id, $pro->id])->count());
        $this->assertSame(0, DB::table('package_changes')->where('entity_id', $lite->id)->count());
        $this->assertSame(1, DB::table('package_features')->where('key', 'inbox_channels')->where('type', 'capacity')->count());
    }
}

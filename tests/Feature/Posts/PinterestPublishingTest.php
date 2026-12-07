<?php

namespace Tests\Feature\Posts;

use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\PostServices\PinterestPostService;
use App\Support\Settings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Feature\Connections\CreatesConnectionTables;
use Tests\TestCase;

/**
 * Pinterest organic Pins against a faked Pinterest API v5: board per
 * account, single image / carousel / link / alt text payloads, the media
 * rules, token refresh with rotation, engagement sync and delete.
 */
class PinterestPublishingTest extends TestCase
{
    use CreatesConnectionTables;

    private const API = 'https://api.pinterest.com/v5/';

    private User $user;

    private SocialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        Schema::create('posts', function ($t) {
            $t->id();
            foreach (['platform', 'post_id', 'group_id', 'page_id', 'title', 'post_url', 'status', 'visibility'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['user_id', 'social_account_id', 'post_category_id', 'impressions', 'saves', 'clicks', 'comments', 'likes', 'views'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->text('content')->nullable();
            $t->text('error_message')->nullable();
            $t->json('platform_metadata')->nullable();
            $t->json('analytics_data')->nullable();
            $t->boolean('schedule_mode')->default(false);
            $t->timestamp('schedule_at')->nullable();
            $t->boolean('expiry_mode')->default(false);
            $t->timestamp('expiry_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('post_media', function ($t) {
            $t->id();
            $t->unsignedBigInteger('post_id');
            foreach (['platform', 'visibility', 'file_name', 'media_type', 'alt_text'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['user_id', 'social_account_id', 'post_category_id', 'media_asset_id', 'file_size', 'width', 'height', 'sort_order'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->text('media_url')->nullable();
            $t->text('thumbnail_url')->nullable();
            $t->decimal('duration_seconds')->nullable();
            $t->timestamps();
        });
        Schema::create('post_categories', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Settings::set('posts.pinterest.base_url', self::API);
        Settings::set('posts.pinterest.client_id', 'pin-client');
        Settings::set('posts.pinterest.client_secret', 'pin-secret');
        Settings::set('posts.pinterest.token_url', self::API . 'oauth/token');

        $this->user = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
        $this->account = SocialAccount::create([
            'user_id' => $this->user->id, 'platform' => 'pinterest', 'platform_account_id' => 'acme', 'name' => 'acme',
            'access_token' => 'pin-token', 'refresh_token' => 'pin-refresh', 'expires_at' => now()->addDays(20),
            'is_token_valid' => true, 'has_posting_permission' => true, 'metadata' => ['settings' => ['board_id' => '111']],
        ]);
        $this->actingAs($this->user);
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
    }

    private function service(): PinterestPostService
    {
        return app(PinterestPostService::class);
    }

    private function image(string $name): array
    {
        return ['media_type' => 'image', 'url' => "https://cdn.test/{$name}", 'file_name' => $name, 'file_size' => 10, 'width' => 1000, 'height' => 1500, 'alt_text' => $name];
    }

    private function pending(array $media, array $data = []): Post
    {
        $result = $this->service()->store($data + ['content' => 'Autumn lookbook', 'title' => 'Lookbook', 'category_id' => 1, 'uploaded_media' => $media], collect([$this->account]));
        $this->assertTrue($result['success'], $result['message']);

        return Post::with(['media', 'socialAccount'])->latest('id')->firstOrFail();
    }

    private function sentPin(): ?array
    {
        $pair = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && $p[0]->url() === self::API . 'pins');

        return $pair ? $pair[0]->data() : null;
    }

    public function test_a_single_image_pin_goes_to_the_chosen_board_with_link_and_alt_text(): void
    {
        Http::fake([self::API . 'pins' => Http::response(['id' => '9001'], 201)]);

        $post = $this->pending([$this->image('a.jpg')], [
            'pinterest_boards' => [$this->account->id => '222'], 'pinterest_link' => 'https://shop.test/autumn', 'pinterest_alt_text' => 'Brown coat on a rail',
        ]);
        $this->assertSame(['board_id' => '222', 'link' => 'https://shop.test/autumn', 'alt_text' => 'Brown coat on a rail'], $post->platform_metadata);
        Http::assertNothingSent();

        $this->assertTrue($this->service()->publishPost($post)['success']);

        $this->assertSame([
            'board_id' => '222', 'title' => 'Lookbook', 'description' => 'Autumn lookbook', 'link' => 'https://shop.test/autumn',
            'alt_text' => 'Brown coat on a rail', 'media_source' => ['source_type' => 'image_url', 'url' => 'https://cdn.test/a.jpg'],
        ], $this->sentPin());
        $post->refresh();
        $this->assertSame(['completed', '9001', 'https://www.pinterest.com/pin/9001/'], [$post->status, $post->post_id, $post->post_url]);
    }

    public function test_two_to_five_images_become_a_carousel_and_the_default_board_is_the_fallback(): void
    {
        Http::fake([self::API . 'pins' => Http::response(['id' => '9002'], 201)]);

        $post = $this->pending([$this->image('a.jpg'), $this->image('b.png'), $this->image('c.jpg')], ['url' => 'https://shop.test']);
        $this->assertSame('111', $post->platform_metadata['board_id']);
        $this->assertSame([0, 1, 2], $post->media->pluck('sort_order')->map(fn ($v) => (int) $v)->all());

        $this->service()->publishPost($post);

        $pin = $this->sentPin();
        $this->assertSame('111', $pin['board_id']);
        $this->assertSame('multiple_image_urls', $pin['media_source']['source_type']);
        $this->assertSame(['https://cdn.test/a.jpg', 'https://cdn.test/b.png', 'https://cdn.test/c.jpg'], array_column($pin['media_source']['items'], 'url'));
        $this->assertSame('https://shop.test', $pin['link']);
    }

    public function test_media_rules_text_only_too_many_images_mixed_video_and_missing_board(): void
    {
        $store = fn (array $media, ?SocialAccount $account = null) => $this->service()->store(['content' => 'x', 'category_id' => 1, 'uploaded_media' => $media], collect([$account ?? $this->account]));

        $this->assertFalse($store([])['success']);
        $this->assertFalse($store(array_map(fn ($i) => $this->image("{$i}.jpg"), range(1, 6)))['success']);
        $this->assertFalse($store([$this->image('a.jpg'), ['media_type' => 'video', 'url' => 'https://cdn.test/v.mp4']])['success']);

        $noBoard = SocialAccount::create(['user_id' => $this->user->id, 'platform' => 'pinterest', 'platform_account_id' => 'other', 'name' => 'other',
            'access_token' => 't', 'expires_at' => now()->addDays(20), 'has_posting_permission' => true]);
        $result = $store([$this->image('a.jpg')], $noBoard);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('other', $result['message']);
        $this->assertSame(0, Post::count());
    }

    public function test_an_expiring_token_is_refreshed_with_continuous_refresh_and_rotated(): void
    {
        $this->account->forceFill(['expires_at' => now()->addHours(2)])->save();
        Http::fake([
            self::API . 'oauth/token' => Http::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 2592000, 'refresh_token_expires_in' => 5184000]),
            self::API . 'pins' => Http::response(['id' => '9003'], 201),
        ]);

        $post = $this->pending([$this->image('a.jpg')]);
        $this->service()->publishPost($post);

        $token = collect(Http::recorded())->first(fn ($p) => str_ends_with($p[0]->url(), 'oauth/token'))[0];
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'pin-refresh', 'continuous_refresh' => 'true'], $token->data());
        $this->assertSame('Basic ' . base64_encode('pin-client:pin-secret'), $token->header('Authorization')[0]);
        $pin = collect(Http::recorded())->first(fn ($p) => $p[0]->url() === self::API . 'pins')[0];
        $this->assertSame('Bearer new-access', $pin->header('Authorization')[0]);

        $account = $this->account->fresh();
        $this->assertSame(['new-access', 'new-refresh'], [$account->access_token, $account->refresh_token]);
        $this->assertTrue($account->expires_at->between(now()->addDays(29), now()->addDays(31)));
    }

    public function test_a_failed_refresh_fails_the_post_and_marks_the_token_invalid(): void
    {
        $this->account->forceFill(['expires_at' => now()->subMinute()])->save();
        Http::fake([self::API . 'oauth/token' => Http::response(['code' => 1, 'message' => 'Invalid refresh token'], 400)]);

        $post = $this->pending([$this->image('a.jpg')]);
        $this->assertFalse($this->service()->publishPost($post)['success']);

        $this->assertSame('failed', $post->fresh()->status);
        $this->assertFalse((bool) $this->account->fresh()->is_token_valid);
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::API . 'pins');
    }

    public function test_a_pinterest_error_is_saved_on_the_post(): void
    {
        Http::fake([self::API . 'pins' => Http::response(['code' => 2, 'message' => 'Board not found.'], 404)]);

        $post = $this->pending([$this->image('a.jpg')]);
        $result = $this->service()->publishPost($post);

        $this->assertFalse($result['success']);
        $this->assertSame(['failed', 'Board not found.'], [$post->fresh()->status, $post->fresh()->error_message]);
    }

    public function test_engagement_reads_pin_analytics(): void
    {
        $post = $this->pending([$this->image('a.jpg')]);
        $post->forceFill(['status' => 'completed', 'post_id' => '9001', 'published_at' => now()->subDays(3)])->save();
        Http::fake([self::API . 'pins/9001/analytics*' => Http::response(['all' => [
            'lifetime_metrics' => ['TOTAL_COMMENTS' => 4, 'TOTAL_REACTIONS' => 12],
            'summary_metrics' => ['IMPRESSION' => 240, 'SAVE' => 20, 'PIN_CLICK' => 37, 'OUTBOUND_CLICK' => 9],
        ]])]);

        $this->assertTrue($this->service()->syncEngagement($post));

        $sent = Http::recorded()[0][0];
        parse_str(parse_url($sent->url(), PHP_URL_QUERY), $query);
        $this->assertSame('IMPRESSION,SAVE,PIN_CLICK,OUTBOUND_CLICK,TOTAL_COMMENTS,TOTAL_REACTIONS', $query['metric_types']);
        $this->assertSame(now()->subDays(3)->toDateString(), $query['start_date']);

        $post->refresh();
        $this->assertSame([240, 20, 9, 4, 12], [(int) $post->impressions, (int) $post->saves, (int) $post->clicks, (int) $post->comments, (int) $post->likes]);
        $this->assertNull($post->views); // not a video: never guessed
        $this->assertSame(37, $post->analytics_data['pinterest']['PIN_CLICK']);
        $this->assertNotNull($post->platform_metadata['engagement_synced_at']);
    }

    public function test_delete_removes_the_pin_and_a_missing_pin_counts_as_deleted(): void
    {
        Http::fake([self::API . 'pins/9001' => Http::response('', 204), self::API . 'pins/9002' => Http::response(['code' => 50, 'message' => 'Pin not found.'], 404)]);

        $post = $this->pending([$this->image('a.jpg')]);
        $post->forceFill(['post_id' => '9001'])->save();
        $this->assertTrue($this->service()->destroy($post)['success']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === self::API . 'pins/9001');

        $post->forceFill(['post_id' => '9002'])->save();
        $this->assertTrue($this->service()->destroy($post)['success']);
    }

    public function test_the_composer_sends_boards_through_validation(): void
    {
        $category = DB::table('post_categories')->insertGetId(['user_id' => $this->user->id, 'name' => 'General']);
        $payload = fn (array $extra) => $extra + [
            'content' => 'Hello', 'category_id' => $category, 'platforms' => ['pinterest'], 'pinterest' => ['pages' => [$this->account->id]], 'schedule_mode' => 0,
        ];

        $this->post(route('admin.posts.store'), $payload(['pinterest_boards' => [$this->account->id => 'not-a-board'], 'pinterest_link' => 'javascript:alert(1)']), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['pinterest_boards.' . $this->account->id, 'pinterest_link']);
    }

    public function test_boards_endpoint_lists_boards_only_for_the_sellers_own_account(): void
    {
        Http::fake([self::API . 'boards*' => Http::response(['items' => [['id' => '111', 'name' => 'Lookbooks', 'privacy' => 'PUBLIC'], ['id' => '222', 'name' => 'Drafts', 'privacy' => 'SECRET']], 'bookmark' => null])]);

        $this->getJson(route('admin.posts.pinterest.boards', ['account' => $this->account->id]))
            ->assertOk()
            ->assertJsonPath('default_board_id', '111')
            ->assertJsonPath('boards.1', ['id' => '222', 'name' => 'Drafts', 'privacy' => 'SECRET'])
            ->assertJsonMissing(['pin-token']);

        $stranger = User::create(['name' => 'Other', 'email' => 'o@example.com', 'password' => bcrypt('x')]);
        $foreign = SocialAccount::create(['user_id' => $stranger->id, 'platform' => 'pinterest', 'platform_account_id' => 'theirs', 'name' => 'theirs',
            'access_token' => 'their-token', 'has_posting_permission' => true]);
        $this->getJson(route('admin.posts.pinterest.boards', ['account' => $foreign->id]))->assertNotFound();
        Http::assertSentCount(1);
    }

    private function fakeConnect(): void
    {
        Http::fake([
            self::API . 'oauth/token' => Http::response(['access_token' => 'cb-access', 'refresh_token' => 'cb-refresh', 'expires_in' => 2592000, 'scope' => 'boards:read,pins:write']),
            self::API . 'user_account' => Http::response(['username' => 'newpinner', 'follower_count' => 5, 'monthly_views' => -1, 'pin_count' => 0]),
            self::API . 'boards*' => Http::response(['items' => [['id' => '333', 'name' => 'Main']]]),
        ]);
    }

    public function test_the_posting_callback_connects_the_account(): void
    {
        $this->fakeConnect();

        $this->withSession(['pinterest_oauth_state' => 'st-1'])
            ->get(route('admin.post-accounts.pinterest.callback', ['code' => 'c1', 'state' => 'st-1']))
            ->assertRedirect()->assertSessionHas('success');

        $account = SocialAccount::where('platform_account_id', 'newpinner')->sole();
        $this->assertSame(['cb-access', 'cb-refresh', '333'], [$account->access_token, $account->refresh_token, $account->metadata['settings']['board_id']]);
        // -1 is Pinterest's "not available": stored as unknown (unsigned column), never as a number.
        $this->assertNull($account->views_count);
        $this->assertSame([5, 0], [(int) $account->followers_count, (int) $account->media_count]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'oauth/token') && $r['continuous_refresh'] === 'true' && $r['grant_type'] === 'authorization_code');
    }

    public function test_a_database_failure_in_the_callback_shows_a_message_not_a_500(): void
    {
        $this->fakeConnect();
        // Production without the latest migration: a column the connect writes is missing.
        Schema::table('social_connections', fn ($t) => $t->dropColumn('ads_authorization_failed_at'));

        $this->withSession(['pinterest_oauth_state' => 'st-2'])
            ->get(route('admin.post-accounts.pinterest.callback', ['code' => 'c2', 'state' => 'st-2']))
            ->assertRedirect()->assertSessionHas('error', 'Pinterest could not be connected. Please try again, or contact support if it keeps happening.');
    }

    public function test_a_rejected_code_with_a_non_json_body_shows_a_message(): void
    {
        Http::fake([self::API . 'oauth/token' => Http::response('<html>Bad Gateway</html>', 502)]);

        $this->withSession(['pinterest_oauth_state' => 'st-3'])
            ->get(route('admin.post-accounts.pinterest.callback', ['code' => 'c3', 'state' => 'st-3']))
            ->assertRedirect()->assertSessionHas('error', 'Failed to connect Pinterest.');
    }
}

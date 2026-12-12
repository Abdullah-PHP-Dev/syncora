<?php

namespace Tests\Feature\Posts;

use App\Models\Post;
use App\Models\PostMedia;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\PackageAccessService;
use App\Services\PackageUsageService;
use App\Services\PostServices\ApiPostService;
use App\Services\PostServices\InstagramPostService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Feature\Connections\CreatesConnectionTables;
use Tests\TestCase;

/**
 * Instagram processes media in the background (videos for minutes). A container that is not ready
 * is kept and checked again by the next publish run, instead of failing with "timed out".
 */
class InstagramContainerWaitTest extends TestCase
{
    use CreatesConnectionTables;

    private InstagramPostService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        Schema::create('posts', function ($t) {
            $t->id();
            $t->string('platform')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('social_account_id')->nullable();
            $t->string('group_id')->nullable();
            $t->text('content')->nullable();
            $t->boolean('schedule_mode')->default(false);
            $t->timestamp('schedule_at')->nullable();
            $t->string('status')->nullable();
            $t->text('error_message')->nullable();
            $t->string('post_id')->nullable();
            $t->json('platform_metadata')->nullable();
            $t->string('visibility')->nullable();
            $t->timestamps();
        });
        Schema::create('post_media', function ($t) {
            $t->id();
            $t->unsignedBigInteger('post_id')->nullable();
            $t->string('media_url')->nullable();
            $t->string('media_type')->nullable();
            $t->string('media_id')->nullable();
            $t->timestamps();
        });

        $this->app->instance(PackageAccessService::class, Mockery::mock(PackageAccessService::class, ['authorize' => null]));
        $usage = Mockery::mock(PackageUsageService::class, ['reserve' => 'reserved']);
        $usage->shouldReceive('persist')->andReturnUsing(fn ($model, $save) => $save());
        $this->app->instance(PackageUsageService::class, $usage);
        $this->service = Mockery::mock(InstagramPostService::class, [app(ApiPostService::class), new Post, new PostMedia])->makePartial()->shouldAllowMockingProtectedMethods();
        $this->service->shouldReceive('ensureValidToken')->andReturn(true);
        $this->service->containerWaitSeconds = 1; // one status read per run, no sleeping in tests
    }

    private function igPost(array $media): Post
    {
        $user = User::forceCreate(['name' => 'Seller', 'email' => 'ig'.uniqid().'@example.com', 'password' => 'x']);
        $account = SocialAccount::forceCreate(['user_id' => $user->id, 'platform' => 'instagram', 'platform_account_id' => 'IG1', 'access_token' => 'tok', 'name' => 'IG']);
        $post = Post::forceCreate(['platform' => 'instagram', 'user_id' => $user->id, 'social_account_id' => $account->id, 'content' => 'Hi', 'status' => 'publishing']);
        foreach ($media as $type) {
            $post->media()->forceCreate(['media_url' => "https://cdn.example.com/a.$type", 'media_type' => $type === 'mp4' ? 'video' : 'image']);
        }

        return $post->fresh(['socialAccount', 'media']);
    }

    /** @param  array<int, string>  $statuses  status_code answers, in order */
    private function fakeGraph(array $statuses, ?string $errorDetail = null): void
    {
        $i = 0;
        $created = 0;
        Http::fake(function ($request) use (&$i, &$created, $statuses, $errorDetail) {
            $url = $request->url();
            if (str_contains($url, '/media_publish')) {
                return Http::response(['id' => 'PUBLISHED1']);
            }
            if (str_contains($url, '/media')) {
                return Http::response(['id' => 'C'.(++$created)]);
            }
            $code = $statuses[min($i++, count($statuses) - 1)];

            return Http::response(['status_code' => $code, 'status' => $code === 'ERROR' ? $errorDetail : null]);
        });
    }

    public function test_a_video_still_processing_waits_for_the_next_run_then_publishes_without_creating_it_again(): void
    {
        $post = $this->igPost(['mp4']);
        $this->fakeGraph(['IN_PROGRESS', 'FINISHED']);

        $first = $this->service->publishPost($post);
        $this->assertTrue($first['processing']);
        $post->refresh();
        $this->assertSame(['pending', 'C1'], [$post->status, $post->platform_metadata['ig_pending']['container_id']]);
        $this->assertNull($post->error_message);

        $second = $this->service->publishPost($post->fresh(['socialAccount', 'media']));
        $this->assertTrue($second['success']);
        $post->refresh();
        $this->assertSame(['completed', 'PUBLISHED1'], [$post->status, $post->post_id]);
        $this->assertArrayNotHasKey('ig_pending', $post->platform_metadata ?? []);
        Http::assertSentCount(4); // create, status, status, publish: the container was not created twice
    }

    public function test_a_carousel_whose_items_are_still_processing_keeps_them_and_continues_next_run(): void
    {
        $post = $this->igPost(['jpg', 'mp4']);
        $this->fakeGraph(['FINISHED', 'IN_PROGRESS', 'FINISHED', 'FINISHED']);

        $this->assertTrue($this->service->publishPost($post)['processing']);
        $this->assertSame(['C1', 'C2'], $post->fresh()->platform_metadata['ig_pending']['children']);

        $this->assertTrue($this->service->publishPost($post->fresh(['socialAccount', 'media']))['success']);
        $this->assertSame('completed', $post->fresh()->status);
        Http::assertSent(fn ($r) => ($r->data()['media_type'] ?? null) === 'CAROUSEL' && $r->data()['children'] === 'C1,C2');
    }

    public function test_an_instagram_processing_error_fails_with_its_reason_instead_of_timed_out(): void
    {
        $post = $this->igPost(['mp4']);
        $this->fakeGraph(['ERROR'], 'Video codec not supported');

        $this->assertFalse($this->service->publishPost($post)['success']);
        $post->refresh();
        $this->assertSame('failed', $post->status);
        $this->assertStringContainsString('Video codec not supported', $post->error_message);
        $this->assertStringNotContainsString('timed out', $post->error_message);
    }

    public function test_it_stops_waiting_after_thirty_minutes(): void
    {
        $post = $this->igPost(['mp4']);
        $this->fakeGraph(['IN_PROGRESS']);
        $this->service->publishPost($post);

        $this->travel(31)->minutes();
        $result = $this->service->publishPost($post->fresh(['socialAccount', 'media']));
        $this->assertFalse($result['success']);
        $this->assertSame('failed', $post->fresh()->status);
        $this->assertStringContainsString('still processing', $post->fresh()->error_message);
    }
}

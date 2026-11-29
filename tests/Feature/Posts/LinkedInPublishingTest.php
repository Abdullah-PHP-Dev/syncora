<?php

namespace Tests\Feature\Posts;

use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\LinkedInText;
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
 * A LinkedIn post end to end: created in the composer (admin.posts.store),
 * then sent by the publishing cron (social:publish-posts). LinkedIn's
 * `commentary` is "little" text - reserved characters must be escaped or
 * LinkedIn shows the caption only up to the first one.
 */
class LinkedInPublishingTest extends TestCase
{
    use CreatesConnectionTables;

    private const API = 'https://api.linkedin.com/rest/';

    /** A real-world caption: parentheses, @, bullets, brackets, hashtags, Arabic, newlines. */
    private const CAPTION = "🌍 About Socialeaz (AI-powered Business Growth Center)\n"
        . "Send your CV to support@socialeaz.com\n"
        . "• 7+ years [content & video]\n"
        . "* Salary <negotiable> | Riyadh ~ hybrid\n"
        . "#Hiring #Saudi_Jobs #وظائف";

    private User $user;
    private SocialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        Schema::create('posts', function ($t) {
            $t->id();
            foreach (['platform', 'post_id', 'group_id', 'title', 'post_url', 'status', 'visibility'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['user_id', 'social_account_id', 'post_category_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->text('content')->nullable();
            $t->text('error_message')->nullable();
            $t->json('platform_metadata')->nullable();
            $t->boolean('schedule_mode')->default(false);
            $t->timestamp('schedule_at')->nullable();
            $t->boolean('expiry_mode')->default(false);
            $t->timestamp('expiry_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        Schema::create('post_media', function ($t) {
            $t->id();
            $t->unsignedBigInteger('post_id')->nullable();
            $t->unsignedBigInteger('media_asset_id')->nullable();
            $t->string('media_url')->nullable();
            $t->string('media_type')->nullable();
            $t->timestamps();
        });
        Schema::create('post_categories', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name')->nullable();
            $t->timestamps();
        });
        Settings::set('posts.linkedin.base_url', self::API);
        $this->user = User::create(['name' => 'Seller', 'email' => 's@example.com', 'password' => bcrypt('x')]);
        $this->account = SocialAccount::create(['user_id' => $this->user->id, 'platform' => 'linkedin', 'platform_account_id' => '99887766', 'name' => 'Socialeaz',
            'access_token' => 'li-token', 'expires_at' => now()->addDays(30), 'is_token_valid' => true, 'has_posting_permission' => true]);
        $this->actingAs($this->user);
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
    }

    public function test_a_composer_post_reaches_linkedin_with_its_whole_caption(): void
    {
        $category = DB::table('post_categories')->insertGetId(['user_id' => $this->user->id, 'name' => 'General']);
        Http::fake([self::API . 'posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:7400000000000000100'])]);

        // 1. The composer saves the post (PostComposer.vue -> admin.posts.store).
        $this->post(route('admin.posts.store'), [
            'content' => self::CAPTION, 'category_id' => $category, 'platforms' => ['linkedin'],
            'linkedin' => ['pages' => [$this->account->id]], 'schedule_mode' => 0,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('success', true);

        $post = Post::where('platform', 'linkedin')->firstOrFail();
        $this->assertSame(['pending', self::CAPTION], [$post->status, $post->content]); // stored as typed
        Http::assertNothingSent(); // nothing goes out from the web request

        // 2. The cron publishes it.
        $this->artisan('social:publish-posts')->assertSuccessful();

        $sent = collect(Http::recorded())->first(fn ($pair) => $pair[0]->url() === self::API . 'posts')[0] ?? null;
        $this->assertNotNull($sent, 'LinkedIn was never called');
        $this->assertSame(
            "🌍 About Socialeaz \\(AI-powered Business Growth Center\\)\n"
            . "Send your CV to support\\@socialeaz.com\n"
            . "• 7+ years \\[content & video\\]\n"
            . "\\* Salary \\<negotiable\\> \\| Riyadh \\~ hybrid\n"
            . "#Hiring #Saudi\\_Jobs #وظائف",
            $sent['commentary']
        );
        // Every word of the caption is in what LinkedIn gets, once escapes are read.
        $this->assertSame(self::CAPTION, LinkedInText::fromLittle($sent['commentary']));
        $this->assertSame(['urn:li:organization:99887766', 'PUBLIC', 'PUBLISHED'], [$sent['author'], $sent['visibility'], $sent['lifecycleState']]);

        $post->refresh();
        $this->assertSame(['completed', 'urn:li:share:7400000000000000100', self::CAPTION], [$post->status, $post->post_id, $post->content]);
    }

    public function test_the_sales_executive_job_post_is_sent_in_full(): void
    {
        // Reported 2026-11-29: LinkedIn showed only "Sales Executive – B2B SaaS Sales" - cut at the first "|".
        $caption = "Sales Executive – B2B SaaS Sales | Remote, Saudi Arabia (Riyadh preferred)\n"
            . "Sales Executive – B2B SaaS Sales | Remote, Saudi Arabia (Riyadh preferred) Company: SocialEaz Employment Type: Full-time Workplace: Remote (Saudi Arabia) – occasional client meetings in Riyadh Department: Sales & Business Development Gender: Female Preferred About SocialEaz SocialEaz is an AI-powered SaaS business growth platform. It helps businesses manage digital marketing, advertising, customer engagement, CRM and business development in one integrated solution. We are expanding across Saudi Arabia and are looking for a driven B2B sales professional to help grow our client base. The Role As a Sales Executive, you will generate and qualify leads, run online product demos, and turn prospects into long-term SocialEaz customers. You will own your pipeline from first contact to closed deal. Key Responsibilities Prospect and generate new B2B leads through calls, email, LinkedIn and referrals Introduce SocialEaz SaaS solutions to business owners and decision-makers Deliver online product demonstrations and sales presentations Qualify leads and convert them into paying customers Manage your sales pipeline and follow-ups in our CRM Build strong relationships with prospective and existing clients Achieve monthly sales and customer acquisition targets Support business expansion in Riyadh and across Saudi Arabia Requirements 1–3 years of experience in B2B sales, inside sales or business development (SaaS or tech is a plus) Excellent communication, negotiation and presentation skills Professional English. Arabic fluency is a strong advantage, and additional languages are a plus Comfortable using CRM tools and online meeting platforms Confident approaching business owners and decision-makers Self-motivated, organized and target-driven Based in Saudi Arabia (Riyadh preferred) What We Offer Competitive base salary + performance-based commission Hands-on experience selling SaaS and AI solutions Clear career growth in B2B sales and business development The chance to join a fast-growing technology company in Saudi Arabia How to Apply Send your CV to careers@socialeaz.com with the subject line \"Application – Sales Executive.\" Learn more: https://socialeaz.com #Hiring #SalesJobs #RiyadhJobs #SaaSSales #B2BSales #SaudiArabiaJobs #SaudiArabiaCareers #SalesExecutive #BusinessDevelopment #LeadGeneration #RemoteJobs #Socialeaz #CRM #Marketing #Jobs";
        $category = DB::table('post_categories')->insertGetId(['user_id' => $this->user->id, 'name' => 'Jobs']);
        Http::fake([self::API . 'posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:7400000000000000200'])]);

        $this->post(route('admin.posts.store'), ['content' => $caption, 'category_id' => $category, 'platforms' => ['linkedin'],
            'linkedin' => ['pages' => [$this->account->id]], 'schedule_mode' => 0], ['Accept' => 'application/json'])->assertOk();
        $this->artisan('social:publish-posts')->assertSuccessful();

        $commentary = collect(Http::recorded())->first(fn ($pair) => $pair[0]->url() === self::API . 'posts')[0]['commentary'];
        $this->assertStringStartsWith('Sales Executive – B2B SaaS Sales \\| Remote, Saudi Arabia \\(Riyadh preferred\\)', $commentary);
        $this->assertStringContainsString('careers\\@socialeaz.com', $commentary);
        $this->assertStringEndsWith('#Socialeaz #CRM #Marketing #Jobs', $commentary); // hashtags unescaped, clickable
        // No reserved character left unescaped anywhere (hashtag # aside).
        $this->assertSame(0, preg_match('/(?<!\\\\)[|{}@\[\]()<>*_~]/u', $commentary));
        $this->assertSame($caption, LinkedInText::fromLittle($commentary)); // every word arrives
        $this->assertSame('completed', Post::where('platform', 'linkedin')->value('status'));
    }

    public function test_hashtags_stay_clickable_and_lookalikes_are_escaped(): void
    {
        $this->assertSame('#coding #دبي C\\# https://x.com/a\\#b \\#', LinkedInText::toLittle('#coding #دبي C# https://x.com/a#b #'));
    }

    public function test_imported_linkedin_text_is_stored_as_plain_text(): void
    {
        $this->assertSame(
            'Follow #coding with Socialeaz - mail support@socialeaz.com (today)',
            LinkedInText::fromLittle('Follow {hashtag|\\#|coding} with @[Socialeaz](urn:li:organization:2414183) - mail support\\@socialeaz.com \\(today\\)')
        );
    }

    public function test_an_edited_caption_is_escaped_too(): void
    {
        $post = Post::forceCreate(['platform' => 'linkedin', 'user_id' => $this->user->id, 'social_account_id' => $this->account->id,
            'post_id' => 'urn:li:share:1', 'status' => 'completed', 'content' => 'Old']);
        Http::fake([self::API . '*' => Http::response(null, 204)]);

        $this->patchJson(route('admin.posts.update', $post->id), ['content' => 'Now (updated) @ 5pm'])->assertOk();

        Http::assertSent(fn (HttpRequest $r) => $r['patch'] === ['$set' => ['commentary' => 'Now \\(updated\\) \\@ 5pm']]);
        $this->assertSame('Now (updated) @ 5pm', $post->fresh()->content);
    }
}

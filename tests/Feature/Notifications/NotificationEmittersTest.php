<?php

namespace Tests\Feature\Notifications;

use App\Mail\PlatformNotificationMail;
use App\Models\Notifications\NotificationDelivery;
use App\Models\Notifications\NotificationEvent;
use App\Models\Notifications\UserNotification;
use App\Models\Post;
use App\Models\Subscription;
use App\Models\WalletTransaction;
use App\Services\Notifications\Emitters\TeamNotifications;
use App\Services\Notifications\Emitters\UsageNotifications;
use App\Services\Notifications\NotificationScanner;
use App\Services\Notifications\Notify;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Notifications\Concerns\CreatesNotificationTables;
use Tests\TestCase;

/** Module events reach the platform from the real state changes. */
class NotificationEmittersTest extends TestCase
{
    use CreatesNotificationTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createNotificationTables();
        Mail::fake();
    }

    private function events(): array
    {
        return NotificationEvent::orderBy('id')->pluck('event')->all();
    }

    private function makePost(array $attributes): Post
    {
        // Inserted directly: creating posts through the composer runs plan allowances, not under test here.
        $id = \Illuminate\Support\Facades\DB::table('posts')->insertGetId($attributes + ['user_id' => $this->owner->id, 'content' => 'Spring offer', 'status' => 'publishing', 'created_at' => now(), 'updated_at' => now()]);

        return Post::findOrFail($id);
    }

    public function test_a_multi_platform_post_is_reported_once_when_every_channel_finished(): void
    {
        $ig = $this->makePost(['platform' => 'instagram', 'group_id' => 'g1']);
        $fb = $this->makePost(['platform' => 'facebook', 'group_id' => 'g1']);
        $li = $this->makePost(['platform' => 'linkedin', 'group_id' => 'g1']);

        $ig->update(['status' => 'completed']);
        $fb->update(['status' => 'failed', 'error_message' => 'Video too long']);
        $this->assertSame([], $this->events(), 'nothing until the last channel finishes');
        $li->update(['status' => 'completed']);

        $this->assertSame(['publishing.partially_published'], $this->events());
        $event = NotificationEvent::firstOrFail();
        $this->assertSame(['succeeded' => 2, 'total' => 3, 'failed' => 'Facebook'], array_intersect_key($event->payload['params'], array_flip(['succeeded', 'total', 'failed'])));
    }

    private const PUBLISHERS = [
        'facebook' => \App\Services\PostServices\MetaPostService::class, 'instagram' => \App\Services\PostServices\InstagramPostService::class,
        'google' => \App\Services\PostServices\GooglePostService::class, 'tiktok' => \App\Services\PostServices\TiktokPostService::class,
        'youtube' => \App\Services\PostServices\YoutubePostService::class, 'x' => \App\Services\PostServices\XPostService::class,
        'linkedin' => \App\Services\PostServices\LinkedInPostService::class, 'whatsapp' => \App\Services\PostServices\WhatsAppPostService::class,
        'threads' => \App\Services\PostServices\ThreadsPostService::class, 'pinterest' => \App\Services\PostServices\PinterestPostService::class,
    ];

    /** Every platform's publisher faked the way the real ones finish: they save the post as completed (or failed). */
    private function fakePublishers(array $failing = []): void
    {
        foreach (['social_accounts' => fn ($t) => [$t->unsignedBigInteger('user_id')->nullable(), $t->string('platform')->nullable(), $t->string('name')->nullable()],
            'post_media' => fn ($t) => [$t->unsignedBigInteger('post_id')->nullable(), $t->string('media_url')->nullable(), $t->string('media_type')->nullable()]] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function ($t) use ($columns) {
                    $t->id();
                    $columns($t);
                    $t->timestamps();
                });
            }
        }
        foreach (self::PUBLISHERS as $platform => $class) {
            $mock = \Mockery::mock($class);
            $mock->shouldReceive('publishPost')->andReturnUsing(function (Post $post) use ($platform, $failing) {
                if (in_array($platform, $failing, true)) {
                    $post->forceFill(['status' => 'failed', 'error_message' => 'The platform refused it'])->save();

                    return ['success' => false, 'message' => 'The platform refused it'];
                }
                $post->forceFill(['status' => 'completed', 'post_id' => $platform.'-123'])->save();

                return ['success' => true];
            });
            $this->app->instance($class, $mock);
        }
    }

    private function emailsTo(string $email): int
    {
        return Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo($email))->count()
            + Mail::sent(\App\Mail\BrandedPlatformMail::class, fn ($m) => $m->hasTo($email))->count();
    }

    public function test_every_platform_published_by_the_scheduler_emails_the_owner_at_once_and_in_the_daily_summary(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(14, 0)->utc());
        $this->owner->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        $this->fakePublishers();
        foreach (array_keys(self::PUBLISHERS) as $platform) {
            $this->makePost(['platform' => $platform, 'status' => 'pending', 'schedule_mode' => 0]);
        }

        $this->artisan('social:publish-posts')->assertSuccessful();

        // One "published" notification per post, in the owner's bell, for all ten platforms.
        $this->assertSame(array_fill(0, 10, 'publishing.post_published'), $this->events());
        $this->assertSame(10, UserNotification::where('user_id', $this->owner->id)->where('event', 'publishing.post_published')->count());
        // One email per published post, right away (never capped by the hourly limit)...
        $this->assertSame(10, Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com'))->count());
        $this->assertSame(10, NotificationDelivery::where('user_id', $this->owner->id)->where('channel', 'email')->where('status', 'sent')->count());

        // ...and the 08:00 summary the next morning (owner's time zone) recaps them in one email.
        $this->travelTo(now('Asia/Riyadh')->addDay()->setTime(8, 5)->utc());
        $this->artisan('notifications:digests')->assertSuccessful();
        $this->assertSame(1, Mail::sent(\App\Mail\BrandedPlatformMail::class, fn ($m) => $m->hasTo('rawda@example.com'))->count(), 'one summary email');
    }

    public function test_a_published_post_waits_for_the_summary_only_when_the_owner_chose_daily(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(14, 0)->utc());
        $this->owner->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        app(\App\Services\Notifications\PreferenceResolver::class)->save($this->owner, $this->owner->id, 'event', 'publishing.post_published', true, 'daily');
        $this->fakePublishers(failing: ['instagram']);
        $this->makePost(['platform' => 'facebook', 'status' => 'pending', 'schedule_mode' => 0]);
        $this->makePost(['platform' => 'instagram', 'status' => 'pending', 'schedule_mode' => 0]);

        $this->artisan('social:publish-posts')->assertSuccessful();
        $this->travel(6)->minutes(); // failures wait a short grouping window
        $this->artisan('notifications:send-due')->assertSuccessful();

        $this->assertSame(['publishing.post_published', 'publishing.post_failed'], $this->events());
        $this->assertSame(1, $this->emailsTo('rawda@example.com')); // the failure; the success waits for 08:00
    }

    /** As the admin "Publish" button stores it (EmailTemplates::publish): the default design with a custom subject. */
    private function adminTemplate(string $key, string $subject, string $locale = 'en'): void
    {
        $content = app(\App\Services\PlatformEmails\TemplateRegistry::class)->defaults($key, $locale);
        $content['subject'] = $subject;
        \Illuminate\Support\Facades\DB::table('platform_email_templates')->insert(['key' => $key, 'locale' => $locale, 'content' => json_encode($content),
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::forget('platform_email_templates_published');
    }

    private function subjectsTo(string $email): array
    {
        return Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo($email))->map(fn ($m) => $m->envelope()->subject)->values()->all();
    }

    public function test_admin_templates_are_used_for_post_emails_sent_one_by_one(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(14, 0)->utc());
        $this->owner->forceFill(['timezone' => 'Asia/Riyadh'])->save();
        $this->adminTemplate('publishing.post_failed', 'ADMIN: your post failed');
        $this->adminTemplate('publishing.post_published', 'ADMIN: your post is live');
        $this->fakePublishers(failing: ['instagram']);
        $this->makePost(['platform' => 'instagram', 'status' => 'pending', 'schedule_mode' => 0]);

        $this->artisan('social:publish-posts')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();
        $this->assertSame(['ADMIN: your post failed'], $this->subjectsTo('rawda@example.com'));

        $this->makePost(['platform' => 'linkedin', 'status' => 'pending', 'schedule_mode' => 0]);
        $this->artisan('social:publish-posts')->assertSuccessful();
        $this->assertContains('ADMIN: your post is live', $this->subjectsTo('rawda@example.com'));
    }

    public function test_a_template_applies_only_to_the_language_it_was_written_in(): void
    {
        $this->owner->forceFill(['locale' => 'ar', 'timezone' => 'Asia/Riyadh'])->save();
        $this->travelTo(now('Asia/Riyadh')->setTime(14, 0)->utc());
        $this->adminTemplate('publishing.post_failed', 'ADMIN: your post failed', 'en'); // English only
        $this->fakePublishers(failing: ['instagram']);
        $this->makePost(['platform' => 'instagram', 'status' => 'pending', 'schedule_mode' => 0]);

        $this->artisan('social:publish-posts')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();

        $subjects = $this->subjectsTo('rawda@example.com');
        $this->assertCount(1, $subjects);
        $this->assertNotSame('ADMIN: your post failed', $subjects[0]); // Arabic reader: built-in Arabic wording
    }

    private function schedulePost(array $attributes = []): Post
    {
        // Saved through Eloquent (the hooks under test); plan allowances are tested on their own.
        $this->app->instance(\App\Services\PackageUsageService::class, new class(app(\App\Services\PackageAccessService::class)) extends \App\Services\PackageUsageService
        {
            public function persist(\Illuminate\Database\Eloquent\Model $model, \Closure $save): mixed
            {
                return $save();
            }
        });

        return Post::forceCreate($attributes + ['user_id' => $this->owner->id, 'platform' => 'facebook', 'content' => 'Spring offer',
            'status' => 'pending', 'schedule_mode' => 1, 'schedule_at' => now()->addDays(2)]);
    }

    public function test_scheduling_a_post_emails_the_person_once_per_multi_platform_post(): void
    {
        $this->actingAs($this->owner);
        $this->schedulePost(['group_id' => 'g9', 'platform' => 'facebook']);
        $this->schedulePost(['group_id' => 'g9', 'platform' => 'instagram']);
        $this->schedulePost(['group_id' => 'g9', 'platform' => 'linkedin']);
        $this->schedulePost(['schedule_mode' => 0, 'schedule_at' => null]); // "publish now": not scheduled
        Notify::flush(); // end of the request

        $this->assertSame(['publishing.post_scheduled'], $this->events());
        $this->assertSame('Facebook, Instagram, LinkedIn', NotificationEvent::sole()->payload['params']['platform']);
        // The person who scheduled it is told (immediately), not only their teammates.
        $this->assertSame(1, Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com'))->count());
    }

    public function test_a_draft_put_on_the_schedule_is_announced_but_a_rolled_back_post_is_not(): void
    {
        $draft = $this->makePost(['platform' => 'x', 'status' => 'draft', 'schedule_mode' => 1, 'schedule_at' => now()->addDay()]);
        try {
            \Illuminate\Support\Facades\DB::transaction(function () {
                $this->schedulePost(['platform' => 'tiktok']);
                throw new \RuntimeException('plan limit reached');
            });
        } catch (\RuntimeException) {
        }
        Notify::flush();
        $this->assertSame([], $this->events());

        $draft->update(['status' => 'pending']);
        Notify::flush();
        $this->assertSame(['publishing.post_scheduled'], $this->events());
    }

    private function inboxTables(): void
    {
        Schema::create('post_comments', function ($t) {
            $t->id();
            foreach (['platform', 'comment_id', 'sender_type', 'user_name', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['user_id', 'social_account_id', 'post_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->text('content')->nullable();
            $t->timestamp('posted_at')->nullable();
            $t->timestamp('imported_at')->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('social_accounts')) {
            Schema::create('social_accounts', function ($t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('platform')->nullable();
                $t->timestamps();
            });
        }
        Schema::create('conversations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('social_account_id');
            $t->unsignedBigInteger('assigned_user_id')->nullable();
            $t->string('platform')->nullable();
            $t->string('customer_name')->nullable();
            $t->timestamps();
        });
        Schema::create('messages', function ($t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            foreach (['direction', 'sender_type', 'type', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('body')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
    }

    public function test_new_comments_and_messages_are_emailed_but_not_imports_or_our_own_replies(): void
    {
        $this->inboxTables();
        $comment = fn (array $a) => \App\Models\PostComment::forceCreate($a + ['user_id' => $this->owner->id, 'platform' => 'instagram', 'user_name' => 'Lina', 'sender_type' => 'customer']);
        $comment(['comment_id' => 'c1', 'content' => 'Love this!']);
        $comment(['comment_id' => 'c2', 'content' => 'What is the price?']);              // buying intent: that email instead
        $comment(['comment_id' => 'c3', 'content' => 'Thanks Lina', 'sender_type' => 'support']); // our reply
        $comment(['comment_id' => 'c4', 'content' => 'Old one', 'posted_at' => now()->subDays(30)]); // history import

        $account = \Illuminate\Support\Facades\DB::table('social_accounts')->insertGetId(['user_id' => $this->owner->id, 'platform' => 'facebook']);
        $conversation = \App\Models\Messaging\Conversation::forceCreate(['social_account_id' => $account, 'platform' => 'facebook', 'customer_name' => 'Omar K']);
        $message = fn (array $a) => \App\Models\Messaging\Message::forceCreate($a + ['conversation_id' => $conversation->id, 'direction' => 'inbound', 'type' => 'text', 'sent_at' => now()]);
        $message(['body' => 'Hello, are you open today?']);
        $message(['body' => 'Sure, we are', 'direction' => 'outbound']);
        $message(['body' => 'Old message', 'sent_at' => now()->subDays(30)]);

        $this->assertSame(['comments.new_comment', 'comments.buying_intent', 'inbox.new_message'], $this->events());
        $new = NotificationEvent::where('event', 'comments.new_comment')->sole();
        $this->assertSame(['author' => 'Lina', 'platform' => 'Instagram'], array_intersect_key($new->payload['params'], array_flip(['author', 'platform'])));

        // New comments/messages fold into one email per 10 minutes (buying intent: per hour), so a busy page is not a flood.
        $this->travel(61)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();
        $sent = Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com'))->count();
        $this->assertSame(3, $sent);
    }

    public function test_admins_can_edit_templates_for_the_new_events(): void
    {
        $registry = app(\App\Services\PlatformEmails\TemplateRegistry::class);
        foreach (['publishing.post_scheduled', 'comments.new_comment', 'inbox.new_message'] as $key) {
            $this->assertTrue($registry->exists($key));
            foreach (['en', 'ar'] as $locale) {
                $this->assertNotSame('', $registry->label($key, $locale));
                $this->assertNotEmpty($registry->defaults($key, $locale)['subject'] ?? null, "$key $locale");
            }
        }
        $this->assertContains('when', $registry->variables('publishing.post_scheduled'));
    }

    public function test_an_interrupted_post_is_never_called_failed(): void
    {
        $post = $this->makePost(['platform' => 'linkedin']);
        $post->update(['status' => 'failed', 'error_message' => 'Publishing was interrupted. Check the platform before posting it again.']);
        $expired = $this->makePost(['platform' => 'instagram']);
        $expired->update(['status' => 'failed', 'error_message' => 'Error validating access token: Session has expired']);

        $this->assertSame(['publishing.post_interrupted', 'publishing.post_failed_reconnect'], $this->events());
        $this->travel(6)->minutes(); // grouped events: sent by the every-minute task after their window
        $this->artisan('notifications:send-due')->assertSuccessful();
        $text = Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com'))->first()->render();
        $this->assertStringContainsString('before posting again', $text);
    }

    public function test_receipts_and_payment_failures_come_from_verified_transaction_state(): void
    {
        $tx = WalletTransaction::create(['transaction_no' => 'TX-1', 'seller_id' => $this->owner->id, 'amount' => 199, 'category' => 'subscription',
            'status' => 'pending', 'meta' => ['bundle_name' => 'Growth']]);
        $tx->update(['status' => 'completed']);
        $this->assertSame([], $this->events(), 'completed but not yet fulfilled: no receipt');
        $tx->update(['fulfilled_at' => now()]);
        $declined = WalletTransaction::create(['transaction_no' => 'TX-2', 'seller_id' => $this->owner->id, 'amount' => 199, 'category' => 'subscription', 'status' => 'pending', 'meta' => []]);
        $declined->update(['status' => 'rejected', 'remarks' => 'Card declined']);

        $this->assertSame(['billing.payment_succeeded', 'billing.payment_failed'], $this->events());
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com') && $m->envelope()->subject === 'Payment received — your Growth plan is active');
        // Billing goes to the paying owner only, never the team.
        Mail::assertNotSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('omar@example.com'));
    }

    public function test_renewal_reminders_go_once_per_threshold(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(10, 0)->utc());
        Subscription::create(['user_id' => $this->owner->id, 'bundle_name' => 'Growth', 'status' => 'active', 'is_active' => true,
            'start_date' => today()->subMonth(), 'end_date' => today()->addDays(7)]);

        app(NotificationScanner::class)->billing();
        app(NotificationScanner::class)->billing();

        $this->assertSame(['billing.subscription_ending'], $this->events());
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com') && str_contains($m->render(), 'Your plan ends in 7 days'));
    }

    public function test_automatic_renewals_are_announced_instead_of_an_ending_plan(): void
    {
        (require database_path('migrations/2026_11_30_140000_add_renewal_fields_to_subscriptions.php'))->up();
        $this->travelTo(now('Asia/Riyadh')->setTime(10, 0)->utc());
        Subscription::forceCreate(['user_id' => $this->owner->id, 'bundle_name' => 'Growth', 'status' => 'active', 'is_active' => true,
            'start_date' => today()->subMonth(), 'end_date' => today()->addDays(7), 'auto_renew' => true,
            'renewal_payment' => ['gateway' => 'tap', 'customer_id' => 'cus_1', 'card_id' => 'card_1', 'agreement_id' => 'pa_1']]);

        app(NotificationScanner::class)->billing();

        $this->assertSame(['billing.subscription_renewing'], $this->events());
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com') && str_contains($m->render(), 'renews in 7 days'));
    }

    public function test_invitations_are_emailed_without_storing_the_one_time_link(): void
    {
        $row = \App\Models\SellerTeamMember::create(['owner_id' => $this->owner->id, 'email' => 'new@example.com', 'role' => 'member', 'permissions' => [],
            'expires_at' => now()->addDays(7), 'token_hash' => hash('sha256', 'secret-token')]);
        TeamNotifications::assigned($this->owner, 'new@example.com', collect([$row]), collect(), 'secret-token');

        $mail = Mail::sent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('new@example.com'))->first();
        $this->assertNotNull($mail);
        $this->assertStringContainsString('secret-token', $mail->render(), 'the email carries the accept link');
        $this->assertStringNotContainsString('secret-token', json_encode(NotificationEvent::firstOrFail()->payload), 'the database never does');
    }

    public function test_usage_threshold_fires_once_per_period(): void
    {
        $subscription = Subscription::create(['user_id' => $this->owner->id, 'status' => 'active', 'is_active' => true, 'start_date' => today()->subDays(3), 'end_date' => today()->addMonth()]);
        UsageNotifications::consumed($subscription, 'ai_credits', 70, 85, 100);
        UsageNotifications::consumed($subscription, 'ai_credits', 85, 90, 100);
        UsageNotifications::consumed($subscription, 'ai_credits', 90, 100, 100);

        $this->assertSame(['usage.threshold_reached', 'usage.limit_reached'], $this->events());
    }

    public function test_password_change_needs_the_current_password_and_sends_an_alert(): void
    {
        $this->owner->forceFill(['password' => bcrypt('old-password-1')])->saveQuietly();
        $url = route('admin.profiles.update', ['profile' => $this->owner->id]);

        $this->actingAs($this->owner)->putJson($url, ['name' => 'Rawda', 'password' => 'NewPassword-2026', 'password_confirmation' => 'NewPassword-2026'])
            ->assertJsonValidationErrors('current_password');
        $this->assertSame([], $this->events());

        $this->putJson($url, ['name' => 'Rawda', 'current_password' => 'old-password-1', 'password' => 'NewPassword-2026', 'password_confirmation' => 'NewPassword-2026'])->assertOk();
        $this->assertSame(['security.password_changed'], $this->events());
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo('rawda@example.com') && $m->envelope()->subject === 'Your Socialeaz password was changed');
    }

    public function test_the_center_lists_reads_and_isolates_each_persons_notifications(): void
    {
        Notify::event('publishing.post_failed', ['workspace' => $this->owner->id, 'dedup' => '1', 'params' => ['platform' => 'X', 'excerpt' => 'e', 'reason' => 'r']]);
        $mine = UserNotification::where('user_id', $this->owner->id)->firstOrFail();
        $theirs = UserNotification::where('user_id', $this->admin->id)->firstOrFail();

        $feed = $this->actingAs($this->owner)->getJson(route('admin.notifications.feed'))->assertOk()->assertJsonPath('unread', 1);
        $this->assertSame("Your X post didn't publish", $feed->json('items.0.title'));
        $this->patchJson(route('admin.notifications.read', $theirs->id))->assertNotFound();
        $this->deleteJson(route('admin.notifications.dismiss', $theirs->id))->assertNotFound();
        $this->postJson(route('admin.notifications.read-all'))->assertOk();
        $this->assertNotNull($mine->fresh()->read_at);
        $this->assertNull($theirs->fresh()->read_at, 'reading mine never touches another person\'s');
        $this->getJson(route('admin.notifications.feed', ['filter' => 'unread']))->assertJsonCount(0, 'items');
    }

    public function test_settings_save_choices_but_refuse_to_turn_off_required_alerts(): void
    {
        $this->actingAs($this->owner)->putJson(route('admin.notifications.settings.update'), [
            'workspace' => 0, 'email_enabled' => '1', 'locale' => 'ar', 'timezone' => 'Asia/Riyadh',
            'events' => ['security.password_changed' => ['email' => 'off', 'in_app' => '0'], 'publishing.post_published' => ['email' => 'off', 'in_app' => '0'], 'not.an_event' => ['email' => 'off']],
        ])->assertOk();

        $this->assertDatabaseHas('notification_preferences', ['user_id' => $this->owner->id, 'key' => 'publishing.post_published', 'email' => 'off']);
        $this->assertDatabaseMissing('notification_preferences', ['key' => 'security.password_changed']);
        $this->assertDatabaseMissing('notification_preferences', ['key' => 'not.an_event']);
        $this->assertSame('ar', $this->owner->fresh()->locale);
        // Overrides only for workspaces the person belongs to.
        $this->putJson(route('admin.notifications.settings.update'), ['workspace' => 999999])->assertNotFound();
    }

    public function test_email_links_open_only_for_their_recipient(): void
    {
        Notify::event('publishing.post_failed', ['workspace' => $this->owner->id, 'dedup' => '1', 'params' => ['platform' => 'X', 'excerpt' => 'e', 'reason' => 'r'], 'url' => '/admin/posts']);
        $event = NotificationEvent::firstOrFail();
        $link = \App\Services\Notifications\Links::email($event, $this->owner);

        $this->actingAs($this->admin)->get($link)->assertForbidden();
        $this->actingAs($this->owner)->get($link.'0')->assertForbidden();
        $this->actingAs($this->owner)->get($link)->assertRedirect();
        $this->assertNotNull(UserNotification::where('user_id', $this->owner->id)->value('read_at'));
    }

    public function test_the_center_and_settings_pages_render_in_both_languages(): void
    {
        foreach (['en' => 'Notification settings', 'ar' => 'إعدادات الإشعارات'] as $locale => $title) {
            app()->setLocale($locale);
            $this->actingAs($this->owner)->get(route('admin.notifications.settings'))->assertOk()->assertSee($title)
                ->assertSee('publishing.post_failed', false); // every optional event has a control
            $this->get(route('admin.notifications.center'))->assertOk();
        }
    }
}

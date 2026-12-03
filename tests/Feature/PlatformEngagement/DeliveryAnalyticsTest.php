<?php

namespace Tests\Feature\PlatformEngagement;

use App\Mail\EngagementMail;
use App\Mail\PlatformNotificationMail;
use App\Models\Notifications\EmailSuppression;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\PlatformEngagement\EngagementEvent;
use App\Models\PlatformEngagement\EngagementSegment;
use App\Models\User;
use App\Services\Notifications\Notify;
use App\Services\PlatformEngagement\Analytics\CampaignStats;
use App\Services\PlatformEngagement\AudienceResolver;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\PreferenceService;
use App\Services\PlatformEngagement\SegmentRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\PlatformEngagement\Concerns\CreatesEngagementTables;
use Tests\TestCase;

/**
 * Platform Engagement, Phase 3: verified provider events (SendGrid stream), what they mean
 * (suppression, complaints), honest analytics, unsubscribe attribution and saved segments.
 * Signatures are real ECDSA P-256 signatures made with a key generated for the test.
 */
class DeliveryAnalyticsTest extends TestCase
{
    use CreatesEngagementTables;

    private \OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEngagementTables(reportSources: true);
        $this->admin->assignRole('seller'); // Omar: a second customer
        $this->privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = openssl_pkey_get_details($this->privateKey)['key'];
        config(['engagement.provider' => 'sendgrid', 'engagement.webhooks.sendgrid_public_key' => trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $public))]);
    }

    /** Runs Weekly Growth on Sunday 6 December: one email to each owner. */
    private function sendWeekly(): EngagementCampaign
    {
        $campaign = app(CampaignRunner::class)->activate(EngagementCampaign::where('name', 'Weekly Growth (Sunday)')->firstOrFail(), $this->superAdmin);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00', 'Asia/Riyadh'));
        $this->artisan('engagement:run')->assertSuccessful();

        return $campaign;
    }

    private function delivery(User $user): EngagementDelivery
    {
        return EngagementDelivery::where('user_id', $user->id)->firstOrFail();
    }

    private function event(EngagementDelivery $delivery, string $event, array $extra = []): array
    {
        return $extra + ['event' => $event, 'email' => $delivery->email, 'eng_delivery' => (string) $delivery->id, 'timestamp' => now()->timestamp,
            'sg_event_id' => 'evt-'.$delivery->id.'-'.$event.'-'.md5(json_encode($extra)), 'sg_message_id' => 'msg-'.$delivery->id];
    }

    private function webhook(array $events, ?string $signatureOverride = null)
    {
        $body = json_encode($events);
        $timestamp = (string) now()->timestamp;
        openssl_sign($timestamp.$body, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->call('POST', route('engagement.webhooks.sendgrid'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => $signatureOverride ?? base64_encode($signature),
        ], $body);
    }

    // ── Webhook ─────────────────────────────────────────────────────────────

    public function test_only_correctly_signed_events_for_our_own_emails_are_recorded_once(): void
    {
        $this->sendWeekly();
        $delivery = $this->delivery($this->owner);
        $delivered = $this->event($delivery, 'delivered');

        $this->webhook([$delivered], base64_encode('forged'))->assertForbidden();
        $tampered = json_encode([$delivered]);
        openssl_sign('1'.$tampered, $sig, $this->privateKey, OPENSSL_ALGO_SHA256);
        $this->call('POST', route('engagement.webhooks.sendgrid'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP' => '2',
            'HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE' => base64_encode($sig)], $tampered)->assertForbidden();
        $this->assertSame(0, EngagementEvent::count(), 'nothing is stored from an unverified request');

        $foreign = ['event' => 'delivered', 'email' => 'customer@shop.test', 'sg_event_id' => 'x1', 'timestamp' => now()->timestamp]; // a customer's Email Marketing event
        $wrongAddress = $this->event($delivery, 'open', ['email' => 'someone@else.test']);
        $unknown = $this->event($delivery, 'click', ['eng_delivery' => '999999']);
        $this->webhook([$delivered, $foreign, $wrongAddress, $unknown])->assertStatus(202)->assertJson(['received' => 4, 'accepted' => 3]);
        $this->webhook([$delivered])->assertStatus(202); // SendGrid retries: at-least-once delivery

        $this->assertSame(['delivered'], EngagementEvent::pluck('type')->all());
        $this->assertNotNull($delivery->fresh()->delivered_at);

        // Off unless configured.
        config(['engagement.provider' => null]);
        $this->webhook([$delivered])->assertNotFound();
    }

    public function test_emails_are_tagged_with_their_delivery_only_on_the_sendgrid_stream(): void
    {
        $this->sendWeekly();
        $delivery = $this->delivery($this->owner);
        Mail::assertSent(EngagementMail::class, function (EngagementMail $mail) use ($delivery) {
            $smtpapi = json_decode($mail->headers()->text['X-SMTPAPI'] ?? '{}', true);

            return $mail->hasTo($this->owner->email) && ($smtpapi['unique_args']['eng_delivery'] ?? null) === (string) $delivery->id
                && str_contains($mail->headers()->text['List-Unsubscribe'], 'd='.$delivery->id);
        });

        Mail::fake();
        config(['engagement.provider' => null]);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 09:00', 'Asia/Riyadh'));
        $this->artisan('engagement:run')->assertSuccessful();
        Mail::assertSent(EngagementMail::class, fn (EngagementMail $mail) => ! isset($mail->headers()->text['X-SMTPAPI']));
    }

    // ── What events mean ───────────────────────────────────────────────────

    public function test_a_hard_bounce_suppresses_the_address_but_a_temporary_block_does_not(): void
    {
        $this->sendWeekly();
        $rawda = $this->delivery($this->owner);
        $omar = $this->delivery($this->admin);
        $this->webhook([
            $this->event($rawda, 'bounce', ['type' => 'bounce', 'reason' => '550 5.1.1 user unknown']),
            $this->event($omar, 'bounce', ['type' => 'blocked', 'reason' => '421 try again later']),
        ])->assertStatus(202);

        $this->assertTrue(EmailSuppression::blocks($this->owner->email));
        $this->assertFalse(EmailSuppression::blocks($this->admin->email));
        $this->assertNotNull($rawda->fresh()->bounced_at);
        $this->assertNull($omar->fresh()->bounced_at, 'a block is not a bounce');

        $this->travelTo(CarbonImmutable::parse('2026-12-13 09:00', 'Asia/Riyadh'));
        $this->artisan('engagement:run')->assertSuccessful();
        $this->assertSame('suppressed', EngagementDelivery::where('user_id', $this->owner->id)->latest('id')->value('reason'));
    }

    public function test_a_spam_complaint_stops_engagement_email_but_not_account_emails(): void
    {
        $this->sendWeekly();
        $this->webhook([$this->event($this->delivery($this->owner), 'spamreport')])->assertStatus(202);

        foreach (EngagementCategory::all() as $category) {
            $this->assertFalse(app(PreferenceService::class)->allows($this->owner, $category), $category->key);
        }
        $this->assertSame('complaint', DB::table('engagement_preferences')->where('user_id', $this->owner->id)->value('source'));
        $this->assertFalse(EmailSuppression::blocks($this->owner->email), 'a complaint is not a global block');

        Mail::fake();
        Notify::event('publishing.post_failed', ['workspace' => $this->owner->id, 'dedup' => 'complaint-test',
            'params' => ['platform' => 'Instagram', 'excerpt' => 'Offer', 'reason' => 'Bad ratio'], 'url' => '/admin/posts']);
        $this->travel(6)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo($this->owner->email));
    }

    public function test_the_unsubscribe_link_is_counted_for_the_campaign_without_any_provider(): void
    {
        config(['engagement.provider' => null]);
        $campaign = $this->sendWeekly();
        $delivery = $this->delivery($this->owner);
        $link = PreferenceService::unsubscribeUrl($this->owner, $campaign->category, $delivery->id);

        $this->post(str_replace('d='.$delivery->id, 'd='.$this->delivery($this->admin)->id, $link))->assertForbidden(); // d is signed
        $this->post($link)->assertOk();
        $this->post($link)->assertOk();

        $this->assertNotNull($delivery->fresh()->unsubscribed_at);
        $this->assertSame(1, EngagementEvent::where('type', 'unsubscribed')->where('provider', 'app')->count());
        $stats = app(CampaignStats::class)->for(['campaign' => $campaign->id]);
        $this->assertSame([2, 1, 50.0, false, null, null], [$stats['sent'], $stats['unsubscribed'], $stats['rates']['unsubscribe'], $stats['tracked'], $stats['delivered'], $stats['rates']['open']]);
    }

    // ── Analytics ──────────────────────────────────────────────────────────

    public function test_rates_come_only_from_provider_events_and_automated_opens_are_not_opens(): void
    {
        $campaign = $this->sendWeekly();
        $before = app(CampaignStats::class)->for(['campaign' => $campaign->id]);
        $this->assertSame([false, 2, null, null, null], [$before['tracked'], $before['sent'], $before['delivered'], $before['opened'], $before['rates']['bounce']], 'not reported yet - never 0');

        $rawda = $this->delivery($this->owner);
        $omar = $this->delivery($this->admin);
        $this->webhook([
            $this->event($rawda, 'processed'), $this->event($rawda, 'delivered'), $this->event($omar, 'delivered'),
            $this->event($rawda, 'open', ['sg_machine_open' => true]), // Apple Mail Privacy Protection
            $this->event($omar, 'open', ['sg_machine_open' => false]), $this->event($omar, 'open', ['sg_machine_open' => false, 'sg_event_id' => 'second-open']),
            $this->event($omar, 'click', ['url' => 'https://socialeaz.com/en/dashboard']),
        ])->assertStatus(202);

        $stats = app(CampaignStats::class)->for(['campaign' => $campaign->id]);
        $this->assertEquals(
            ['tracked' => true, 'sent' => 2, 'delivered' => 2, 'opened' => 1, 'clicked' => 1, 'bounced' => 0, 'machine_opens' => 1],
            array_intersect_key($stats, array_flip(['tracked', 'sent', 'delivered', 'opened', 'clicked', 'bounced', 'machine_opens'])),
        );
        $this->assertSame(['delivered' => 100.0, 'bounce' => 0.0, 'open' => 50.0, 'click' => 50.0, 'unsubscribe' => 0.0], $stats['rates']);
        $this->assertNull($rawda->fresh()->opened_at);

        $this->actingAs($this->superAdmin);
        $this->get(route('admin.platform-engagement.campaigns.show', $campaign))->assertOk()->assertSee('50% open rate (approximate)')->assertSee(__('engagement.analytics.machine_opens', ['n' => 1]));
        $execution = $campaign->executions()->firstOrFail();
        $this->get(route('admin.platform-engagement.executions.show', $execution))->assertOk()->assertSee(__('engagement.analytics.clicked'));
        $this->get(route('admin.platform-engagement.overview'))->assertOk()->assertSee(__('engagement.analytics.last_30_days'));
    }

    public function test_without_a_provider_the_dashboard_says_not_reported(): void
    {
        config(['engagement.provider' => null]);
        $this->sendWeekly();
        $this->actingAs($this->superAdmin)->get(route('admin.platform-engagement.overview'))->assertOk()
            ->assertSee(__('engagement.analytics.not_reported_hint'))->assertDontSee(__('engagement.analytics.rate_open', ['rate' => '0%']));
    }

    // ── Segments ───────────────────────────────────────────────────────────

    public function test_segment_rules_are_a_strict_whitelist(): void
    {
        $rules = app(SegmentRules::class);
        $bad = [
            ['field' => 'email', 'op' => 'is', 'value' => 'x'],                                 // unknown field
            ['field' => 'locale', 'op' => 'gt', 'value' => 'ar'],                               // operator not allowed for the field
            ['field' => 'locale', 'op' => 'is', 'value' => "ar' OR 1=1 --"],                    // value outside the choices
            ['field' => 'connected_accounts', 'op' => 'gte', 'value' => '1; DROP TABLE users'], // not a number
            ['field' => 'plan', 'op' => 'in', 'value' => [999999]],                             // no such plan
        ];
        foreach ($bad as $condition) {
            $this->assertThrows(fn () => $rules->normalize(['match' => 'all', 'conditions' => [$condition]]), ValidationException::class);
        }
        $this->assertThrows(fn () => $rules->normalize(['match' => 'all', 'conditions' => array_fill(0, 11, ['field' => 'locale', 'op' => 'is', 'value' => 'en'])]), ValidationException::class);
        $this->assertThrows(fn () => $rules->normalize(['match' => 'sql', 'conditions' => [['field' => 'locale', 'op' => 'is', 'value' => 'en']]]), ValidationException::class);
        $this->assertSame(
            ['match' => 'any', 'conditions' => [['field' => 'connected_accounts', 'op' => 'gte', 'value' => 2]]],
            $rules->normalize(['match' => 'any', 'conditions' => [['field' => 'connected_accounts', 'op' => 'gte', 'value' => '2', 'extra' => 'ignored'], ['field' => '']]]),
        );
    }

    public function test_a_saved_segment_narrows_a_campaigns_audience(): void
    {
        $noor = User::factory()->create(['name' => 'Noor', 'email' => 'noor@example.com', 'locale' => 'ar']);
        $noor->assignRole('seller');
        $this->admin->forceFill(['locale' => 'en'])->save(); // Omar: English, one broken account
        $workspace = User::factory()->create(['email' => 'ws@example.com', 'workspace_owner_id' => $this->owner->id]);
        DB::table('social_accounts')->insert([['user_id' => $workspace->id, 'is_token_valid' => true], ['user_id' => $this->owner->id, 'is_token_valid' => true], ['user_id' => $this->admin->id, 'is_token_valid' => false]]);

        $this->actingAs($this->superAdmin)->post(route('admin.platform-engagement.segments.store'), [
            'name' => 'Connected or Arabic', 'match' => 'any',
            'conditions' => [['field' => 'connected_accounts', 'op' => 'gte', 'value' => '2'], ['field' => 'locale', 'op' => 'is', 'value' => 'ar']],
        ])->assertRedirect();
        $segment = EngagementSegment::firstOrFail();
        $this->get(route('admin.platform-engagement.segments.edit', $segment))->assertOk()->assertSee(__('engagement.segments.count', ['total' => 2, 'reachable' => 2]));

        $campaign = EngagementCampaign::where('name', 'Weekly Growth (Sunday)')->firstOrFail();
        $campaign->forceFill(['audience' => ['plan' => 'all', 'segment_id' => $segment->id]])->save();
        $people = [];
        app(AudienceResolver::class)->each($campaign->fresh('category'), function (User $p) use (&$people) {
            $people[] = $p->email;
        });
        sort($people);
        $this->assertSame(['noor@example.com', 'rawda@example.com'], $people, 'Rawda: 2 accounts across her workspaces; Noor: Arabic; Omar: neither');

        // In use: can't be deleted. A segment that disappears means nobody, never everyone.
        $campaign->forceFill(['status' => 'draft'])->save();
        $this->delete(route('admin.platform-engagement.segments.destroy', $segment))->assertStatus(422);
        DB::table('engagement_segments')->delete();
        $this->assertSame(0, app(AudienceResolver::class)->estimate($campaign->fresh('category'))['eligible']);
    }

    public function test_segment_and_analytics_screens_are_super_admin_only(): void
    {
        $segment = EngagementSegment::create(['name' => 'S', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'locale', 'op' => 'is', 'value' => 'en']]]]);
        $this->actingAs($this->owner);
        $this->get(route('admin.platform-engagement.segments.index'))->assertForbidden();
        $this->get(route('admin.platform-engagement.segments.edit', $segment))->assertForbidden();
        $this->post(route('admin.platform-engagement.segments.store'), ['name' => 'x', 'match' => 'all', 'conditions' => [['field' => 'locale', 'op' => 'is', 'value' => 'en']]])->assertForbidden();
        $this->delete(route('admin.platform-engagement.segments.destroy', $segment))->assertForbidden();
        $this->assertSame(1, EngagementSegment::count());

        $this->actingAs($this->superAdmin)->get(route('admin.platform-engagement.segments.index'))->assertOk()->assertSee('S');
        $this->get(route('admin.platform-engagement.segments.create'))->assertOk()->assertSee('data-pen-rules', false);
    }

    public function test_the_phase_three_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $migration = require database_path('migrations/2026_12_05_100000_add_engagement_analytics_and_segments.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('engagement_events'));
        $this->assertFalse(Schema::hasTable('engagement_segments'));
        $this->assertFalse(Schema::hasColumn('engagement_deliveries', 'delivered_at'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('engagement_deliveries', 'unsubscribed_at'));
        $this->assertTrue(Schema::hasTable('engagement_events'));
    }
}

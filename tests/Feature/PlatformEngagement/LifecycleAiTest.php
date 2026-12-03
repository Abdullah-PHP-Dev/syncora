<?php

namespace Tests\Feature\PlatformEngagement;

use App\Mail\EngagementMail;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\User;
use App\Services\PlatformEngagement\AiRecommendations;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementSettings;
use App\Services\PlatformEngagement\LifecycleTriggers;
use App\Services\PlatformEngagement\Recommendations;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\PlatformEngagement\Concerns\CreatesEngagementTables;
use Tests\TestCase;

/**
 * Platform Engagement, Phase 4: lifecycle triggers (inactivity stages, upgrade recommendation) that
 * reach each person once per episode and never duplicate the transactional billing reminders, and
 * AI-written recommendations from verified figures only - cached, limited, priced, with a fallback.
 * The AI provider is always faked (Http::fake); nothing here proves the live Gemini behaviour.
 */
class LifecycleAiTest extends TestCase
{
    use CreatesEngagementTables;

    private const TZ = 'Asia/Riyadh';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEngagementTables(reportSources: true);
        Http::preventStrayRequests();
    }

    private function campaign(string $name): EngagementCampaign
    {
        return EngagementCampaign::where('name', $name)->firstOrFail();
    }

    private function runAt(string $wallClock): void
    {
        $this->travelTo(CarbonImmutable::parse($wallClock, self::TZ));
        $this->artisan('engagement:run')->assertSuccessful();
    }

    /** @return string[] addresses that received an engagement email so far, in order */
    private function sentTo(): array
    {
        return Mail::sent(EngagementMail::class)->map(fn (EngagementMail $m) => $m->to[0]['address'])->values()->all();
    }

    private function seller(User $user, array $attributes = []): User
    {
        $user->assignRole('seller');
        $user->forceFill($attributes)->save();
        DB::table('seller_team_members')->where('user_id', $user->id)->delete(); // their own customer now

        return $user;
    }

    private function enableAi(array $settings = []): void
    {
        Settings::set('gemini_api_key', 'gemini-test-key');
        EngagementSettings::save(array_merge(EngagementSettings::all(), ['ai_enabled' => true, 'ai_input_price' => 0.3, 'ai_output_price' => 2.5], $settings));
    }

    private ?\Closure $aiReply = null;

    /** One fake for the whole test (Http::fake stubs stack, first match wins); each call swaps the answer. */
    private function fakeAi(string|\Closure $text, int $status = 200): void
    {
        $this->aiReply = $text instanceof \Closure ? $text : fn () => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['recommendation' => $text])]]]]],
            'usageMetadata' => ['promptTokenCount' => 400, 'candidatesTokenCount' => 100],
        ], $status);
        static $registered = [];
        if (! isset($registered[spl_object_id($this)])) {
            $registered[spl_object_id($this)] = true;
            Http::fake(['generativelanguage.googleapis.com/*' => fn () => ($this->aiReply)()]);
        }
    }

    // ── Lifecycle triggers ──────────────────────────────────────────────────

    public function test_inactivity_stage_reaches_each_person_once_per_quiet_spell(): void
    {
        $this->owner->forceFill(['last_active_at' => now()->subDays(8)])->save();          // Rawda: entering the 7-day stage
        $this->seller($this->publisher, ['last_active_at' => now()->subDays(60)]);          // Sara: long gone - not "just entered"
        $this->seller($this->outsider, ['last_active_at' => null]);                         // Lina: activity unknown - never matches
        $campaign = app(CampaignRunner::class)->activate($this->campaign('Re-engagement: inactive 7 days'), $this->superAdmin);

        $this->runAt('2026-12-04 10:00');
        $this->assertSame(['rawda@example.com'], $this->sentTo());
        $delivery = EngagementDelivery::where('user_id', $this->owner->id)->firstOrFail();
        $this->assertStringStartsWith('inactive:', $delivery->episode);
        Mail::assertSent(EngagementMail::class, function (EngagementMail $mail) {
            $html = $mail->render();

            return str_contains($html, 'it has been 9 days') && str_contains($html, 'Connect your first social account'); // rule-based, from her own 0 accounts
        });

        // Daily runs: not again for the same quiet spell.
        foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $day) {
            $this->runAt($day.' 10:00');
        }
        $this->assertSame(['rawda@example.com'], $this->sentTo());

        // She comes back, then goes quiet again: a new episode, a new email once she reaches 7 days.
        $this->owner->forceFill(['last_active_at' => CarbonImmutable::parse('2026-12-07 12:00', self::TZ)])->save();
        foreach (['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15'] as $day) {
            $this->runAt($day.' 10:00');
        }
        $this->assertSame(['rawda@example.com', 'rawda@example.com'], $this->sentTo());
        $this->assertCount(2, EngagementDelivery::where('engagement_campaign_id', $campaign->id)->where('status', 'sent')->distinct()->pluck('episode'));
    }

    public function test_someone_who_comes_back_before_the_send_does_not_get_it_and_the_run_is_retryable(): void
    {
        $this->owner->forceFill(['last_active_at' => now()->subDays(16)])->save();
        app(CampaignRunner::class)->activate($this->campaign('Re-engagement: inactive 15 days'), $this->superAdmin);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00', self::TZ));
        app(CampaignRunner::class)->startDue(); // resolves (sync queue) without sending
        $delivery = EngagementDelivery::where('user_id', $this->owner->id)->firstOrFail();
        $this->assertSame('queued', $delivery->status);

        $this->owner->forceFill(['last_active_at' => now()])->save();
        $this->assertSame('skipped', app(CampaignRunner::class)->send($delivery->id));
        $this->assertSame('no_longer_applies', $delivery->fresh()->reason);
        Mail::assertNothingSent();
        $this->assertContains('no_longer_applies', LifecycleTriggers::RETRYABLE);
    }

    public function test_upgrade_recommendation_waits_for_billing_notices_and_goes_once_per_free_subscription(): void
    {
        $free = DB::table('bundles')->insertGetId(['name_en' => 'Free', 'name_ar' => 'مجانية', 'is_free' => true, 'created_at' => now(), 'updated_at' => now()]);
        $pro = DB::table('bundles')->insertGetId(['name_en' => 'Pro', 'name_ar' => 'برو', 'is_free' => false, 'price' => 99, 'created_at' => now(), 'updated_at' => now()]);
        $subscribe = fn (User $u, int $bundle) => DB::table('subscriptions')->insert(['user_id' => $u->id, 'bundle_id' => $bundle, 'status' => 'active', 'is_active' => true,
            'start_date' => '2026-10-01', 'created_at' => now(), 'updated_at' => now()]);
        $old = CarbonImmutable::parse('2026-10-01');
        $this->owner->forceFill(['created_at' => $old, 'last_active_at' => now()->subDay()])->save();       // free, active → yes
        $this->seller($this->admin, ['created_at' => $old, 'last_active_at' => now()]);                      // paid → no
        $this->seller($this->publisher, ['created_at' => $old, 'last_active_at' => now()]);                  // free, but just got a usage notice
        $this->seller($this->outsider, ['created_at' => $old, 'last_active_at' => now()->subDays(40)]);      // free, not active lately → no
        $subscribe($this->owner, $free);
        $subscribe($this->admin, $pro);
        $subscribe($this->publisher, $free);
        $subscribe($this->outsider, $free);
        DB::table('notification_events')->insert(['event' => 'usage.threshold_reached', 'workspace_id' => $this->publisher->id, 'dedup_key' => 'usage-test',
            'priority' => 1, 'occurred_at' => now()->subDay()]);

        app(CampaignRunner::class)->activate($this->campaign('Upgrade recommendation (free plan)'), $this->superAdmin);
        $this->runAt('2026-12-04 10:00');
        $this->assertSame(['rawda@example.com'], $this->sentTo());
        Mail::assertSent(EngagementMail::class, fn (EngagementMail $m) => str_contains($m->render(), '/subscription/plans'));

        $this->runAt('2026-12-05 10:00');
        $this->runAt('2026-12-06 10:00'); // Sara's cool-down after the transactional notice is over
        $this->runAt('2026-12-07 10:00');
        $this->assertSame(['rawda@example.com', 'sara@example.com'], $this->sentTo(), 'each free subscription once; the paid and inactive owners never');
    }

    public function test_billing_reminders_stay_transactional_and_triggers_are_whitelisted(): void
    {
        $this->assertSame(['inactive', 'upgrade'], LifecycleTriggers::TYPES, 'trial/expiry/renewal reminders are NotificationScanner\'s');
        foreach ([['type' => 'trial_ending'], ['type' => 'subscription_expiring'], ['type' => 'inactive', 'days' => 0], ['type' => 'inactive', 'days' => 9999]] as $bad) {
            try {
                app(LifecycleTriggers::class)->normalize($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertNull(app(LifecycleTriggers::class)->normalize(['type' => 'none']));

        // From the form: normalized, and a one-time schedule can't carry a trigger.
        $this->actingAs($this->superAdmin)->post(route('admin.platform-engagement.campaigns.store'), [
            'name' => 'Quiet 45', 'engagement_category_id' => EngagementCategory::where('key', 'reengagement')->value('id'),
            'engagement_template_id' => $this->campaign('Re-engagement: inactive 7 days')->engagement_template_id, 'recipient_mode' => 'owners',
            'audience' => ['plan' => 'all'], 'schedule' => ['type' => 'once', 'at' => '2026-12-20 10:00'],
            'trigger' => ['type' => 'inactive', 'days' => '45', 'window' => '', 'after_days' => '14', 'sql' => 'x'], 'ai_recommendation' => '1',
            'timezone' => self::TZ, 'send_mode' => 'campaign_time', 'default_locale' => 'en', 'catch_up_hours' => 6,
        ])->assertRedirect();
        $campaign = $this->campaign('Quiet 45');
        $this->assertSame(['type' => 'inactive', 'days' => 45, 'window' => 7], $campaign->trigger);
        $this->assertTrue($campaign->ai_recommendation);
        $this->assertContains(__('engagement.errors.trigger_needs_recurring'), app(CampaignRunner::class)->readiness($campaign->load('category', 'template.contents')));
    }

    // ── Recommendations ─────────────────────────────────────────────────────

    public function test_rule_based_recommendation_uses_only_known_figures(): void
    {
        $rules = app(Recommendations::class);
        $this->assertSame(__('engagement.recommendations.general', [], 'en'), $rules->text([], 'en'), 'no figures (team member): the general tip');
        $text = $rules->text(['connected_accounts' => '0', 'scheduled_posts' => '0', 'posts_published' => '0'], 'en');
        $this->assertStringContainsString('Connect your first social account', $text);
        $this->assertStringContainsString('Nothing is scheduled yet', $text);
        $this->assertSame(0, preg_match('/\d/', $text), 'never states a figure');
        $this->assertStringContainsString('أعد استخدام', $rules->text(['posts_published' => '12', 'total_engagements' => '1,284', 'scheduled_posts' => '3'], 'ar'));
    }

    public function test_ai_text_comes_from_verified_figures_only_and_is_cached_and_priced(): void
    {
        $this->enableAi();
        $this->fakeAi('You published 24 posts with 1,284 engagements in November 2026 - schedule the next ones now.');
        $campaign = $this->campaign('Re-engagement: inactive 7 days');
        $vars = ['report_period_label' => 'November 2026', 'posts_published' => '24', 'total_engagements' => '1,284', 'connected_accounts' => '3',
            'user_email' => 'rawda@example.com', 'first_name' => 'Rawda', 'organization_name' => 'Secret Co'];
        $ai = app(AiRecommendations::class);

        $first = $ai->for($this->owner, $campaign, $vars, 'en');
        $again = $ai->for($this->owner, $campaign, $vars, 'en');
        $this->assertSame('ai', $first['source']);
        $this->assertSame(['text' => $first['text'], 'source' => 'cached'], $again);
        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) {
            $body = $request->body();

            return $request->hasHeader('x-goog-api-key', 'gemini-test-key') && ! str_contains($request->url(), 'gemini-test-key')
                && str_contains($body, '1,284') && ! str_contains($body, 'rawda@example.com') && ! str_contains($body, 'Rawda') && ! str_contains($body, 'Secret Co');
        });
        $row = DB::table('engagement_ai_contents')->first();
        $this->assertSame([400, 100], [(int) $row->prompt_tokens, (int) $row->output_tokens]);
        $this->assertEqualsWithDelta(0.00037, (float) $row->cost_usd, 0.0000001); // (400 × 0.3 + 100 × 2.5) / 1M
        $this->assertSame(1, $ai->usage()['calls']);

        // Estimate for a run of 5000: capped by the monthly limit (1000, one already used).
        $estimate = $ai->estimate(5000);
        $this->assertSame([999, 4001], [$estimate['calls'], $estimate['over_limit']]);
        $this->assertEqualsWithDelta(999 * (450 * 0.3 + 120 * 2.5) / 1_000_000, $estimate['cost_usd'], 0.000001);
    }

    public function test_ai_never_invents_numbers_and_every_failure_falls_back_to_the_rules(): void
    {
        $campaign = $this->campaign('Re-engagement: inactive 7 days');
        $vars = ['report_period_label' => 'November 2026', 'posts_published' => '24', 'connected_accounts' => '0'];
        $ai = app(AiRecommendations::class);
        $source = fn (array $v = null, ?User $u = null) => $ai->for($u ?? $this->owner, $campaign, $v ?? $vars, 'en')['source'];

        $this->assertSame('fallback:disabled', $source());
        $this->enableAi();
        $this->fakeAi('Your engagement grew 45% - post 3 times a week.');
        $this->assertSame('fallback:rejected', $source(), 'numbers that are not her figures');
        $this->fakeAi('ارتفع تفاعلك ٤٥٪');
        $this->assertSame('fallback:rejected', $source(['posts_published' => '25'] + $vars), 'Arabic-Indic digits are checked too');
        $this->fakeAi('See https://evil.test for tips.');
        $this->assertSame('fallback:rejected', $source(['posts_published' => '26'] + $vars));
        $this->fakeAi('fine', 500);
        $this->assertSame('fallback:error', $source(['posts_published' => '27'] + $vars));
        $this->fakeAi(fn () => throw new ConnectionException('cURL error 28 for https://generativelanguage.googleapis.com/?key=leak'));
        $this->assertSame('fallback:error', $source(['posts_published' => '28'] + $vars));
        $this->assertSame('fallback:no_figures', $source(['report_period_label' => 'November 2026']), 'a team member has no figures: no call');
        $this->assertSame(0, DB::table('engagement_ai_contents')->count(), 'nothing rejected is cached');

        $this->fakeAi('Connect an account, then plan your 24 posts again.');
        $calls = Http::recorded()->count();
        EngagementSettings::save(array_merge(EngagementSettings::all(), ['ai_monthly_limit' => 0]));
        $this->assertSame('fallback:monthly_limit', $source());
        $this->assertSame($calls, Http::recorded()->count(), 'over the limit: no call');
        EngagementSettings::save(array_merge(EngagementSettings::all(), ['ai_monthly_limit' => 10]));
        Settings::set('gemini_api_key', '');
        $this->assertSame('fallback:no_api_key', $source());

        $this->assertSame(['1284', '24.5', '7'], AiRecommendations::numbers('١٬٢٨٤ and 24.50 and 007'));
    }

    public function test_ai_campaign_end_to_end_dry_run_never_calls_the_ai(): void
    {
        $this->enableAi();
        $this->fakeAi('Connect a social account today and plan a few posts for this week.');
        $this->owner->forceFill(['last_active_at' => now()->subDays(8)])->save();
        $campaign = $this->campaign('Re-engagement: inactive 7 days');
        $campaign->forceFill(['ai_recommendation' => true])->save();
        app(CampaignRunner::class)->activate($campaign, $this->superAdmin);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', self::TZ));

        $this->actingAs($this->superAdmin)->get(route('admin.platform-engagement.campaigns.dry-run', $campaign))
            ->assertOk()->assertSee(__('engagement.dry_run.recommendation_source.fallback'))->assertSee('$0.0004'); // 1 recipient × 450/120 tokens
        Http::assertNothingSent();
        $this->assertSame(0, EngagementDelivery::count());

        $this->runAt('2026-12-04 10:00');
        Mail::assertSent(EngagementMail::class, fn (EngagementMail $m) => str_contains($m->render(), 'Connect a social account today and plan a few posts'));
        Http::assertSentCount(1);
    }

    public function test_only_super_admins_change_ai_settings_and_values_are_validated(): void
    {
        $payload = ['send_rate_per_minute' => 120, 'batch_size' => 500, 'cap_per_day' => 1, 'cap_per_week' => 3, 'fallback_locale' => 'en',
            'timezone' => self::TZ, 'catch_up_hours' => 6, 'ai_enabled' => '1', 'ai_monthly_limit' => 200, 'ai_input_price' => '0.3', 'ai_output_price' => '2.5'];
        $this->actingAs($this->owner)->put(route('admin.platform-engagement.settings.update'), $payload)->assertForbidden();
        $this->assertFalse((bool) EngagementSettings::get('ai_enabled'), 'off by default');

        $this->actingAs($this->superAdmin)->put(route('admin.platform-engagement.settings.update'), ['ai_monthly_limit' => -1] + $payload)->assertSessionHasErrors('ai_monthly_limit');
        $this->actingAs($this->superAdmin)->put(route('admin.platform-engagement.settings.update'), $payload)->assertSessionHasNoErrors();
        $this->assertTrue(EngagementSettings::get('ai_enabled'));
        $this->assertSame([200, 0.3, 2.5], [EngagementSettings::get('ai_monthly_limit'), EngagementSettings::get('ai_input_price'), EngagementSettings::get('ai_output_price')]);
        $this->actingAs($this->superAdmin)->get(route('admin.platform-engagement.settings'))->assertOk()->assertSee(__('engagement.ai.title'));
    }

    public function test_the_phase_four_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $migration = require database_path('migrations/2026_12_06_100000_add_engagement_lifecycle_and_ai.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('engagement_ai_contents'));
        $this->assertFalse(Schema::hasColumn('engagement_deliveries', 'episode'));
        $this->assertFalse(Schema::hasColumn('engagement_campaigns', 'trigger'));
        $this->assertSame(7, EngagementCampaign::count(), 'starter content is kept');

        $migration->up();
        $migration->up(); // re-runnable
        $this->assertTrue(Schema::hasColumn('engagement_campaigns', 'ai_recommendation'));
        $this->assertTrue(collect(Schema::getIndexes('engagement_deliveries'))->contains(fn ($i) => $i['name'] === 'engagement_deliveries_episode'));
        $this->assertSame(7, EngagementCampaign::count());
        $this->assertSame(['type' => 'inactive', 'days' => 7, 'window' => 7], $this->campaign('Re-engagement: inactive 7 days')->trigger, 'a starter draft gets its trigger back');
    }
}

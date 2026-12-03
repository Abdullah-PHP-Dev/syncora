<?php

namespace Tests\Feature\PlatformEngagement;

use App\Mail\EngagementMail;
use App\Mail\PlatformNotificationMail;
use App\Models\Notifications\EmailSuppression;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\PlatformEngagement\EngagementExecution;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Models\PlatformEngagement\EngagementTemplateContent;
use App\Models\User;
use App\Services\Notifications\Notify;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementSettings;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\PreferenceService;
use App\Services\PlatformEngagement\ScheduleCalculator;
use App\Services\PlatformEngagement\StarterContent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\CreatesAdminSettingsTable;
use Tests\Feature\Notifications\Concerns\CreatesNotificationTables;
use Tests\TestCase;

/**
 * Platform Engagement, Phase 1: scheduling, duplicate protection, audience and consent,
 * templates (EN/AR, safe rendering), admin access. Mail is faked: nothing is really sent.
 * Recipients: Rawda (seller, account owner) and the team from CreatesNotificationTables.
 */
class PlatformEngagementTest extends TestCase
{
    use CreatesAdminSettingsTable, CreatesNotificationTables;

    private User $superAdmin;

    private const TZ = 'Asia/Riyadh';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createNotificationTables();
        $this->createAdminSettingsTable();
        (require database_path('migrations/2026_12_03_100000_create_platform_engagement_tables.php'))->up();
        (require database_path('migrations/2026_12_03_100100_seed_platform_engagement_starter_content.php'))->up();
        Mail::fake();
        $this->superAdmin = User::factory()->create(['name' => 'Platform Admin', 'email' => 'root@example.com']);
        $this->superAdmin->assignRole(Role::findOrCreate('admin', 'web'));
        Role::findOrCreate('customer_support', 'web');
        // Thursday 3 December 2026, 10:00 in Riyadh.
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', self::TZ));
    }

    private function at(string $wallClock): void
    {
        $this->travelTo(CarbonImmutable::parse($wallClock, self::TZ));
    }

    private function runScheduler(): void
    {
        $this->artisan('engagement:run')->assertSuccessful();
    }

    private function weekly(): EngagementCampaign
    {
        return EngagementCampaign::where('name', 'Weekly Growth (Sunday)')->firstOrFail();
    }

    private function monthly(): EngagementCampaign
    {
        return EngagementCampaign::where('name', 'Monthly Kickoff (1st of the month)')->firstOrFail();
    }

    private function activate(EngagementCampaign $campaign, array $changes = []): EngagementCampaign
    {
        if ($changes) {
            $campaign->forceFill($changes)->save();
        }

        return app(CampaignRunner::class)->activate($campaign->fresh(), $this->superAdmin);
    }

    private function sentTo(User $user): int
    {
        return Mail::sent(EngagementMail::class, fn ($m) => $m->hasTo($user->email))->count();
    }

    private function campaignFor(string $schedule, array $extra = []): EngagementCampaign
    {
        return new EngagementCampaign($extra + ['schedule' => json_decode($schedule, true), 'timezone' => self::TZ, 'send_mode' => 'campaign_time', 'catch_up_hours' => 6]);
    }

    // ── Starter content ─────────────────────────────────────────────────────

    public function test_starter_campaigns_are_drafts_with_valid_published_english_and_arabic_templates(): void
    {
        $this->assertSame(8, EngagementCategory::count());
        $this->assertSame(['monthly_report', 'weekly_growth'], EngagementCategory::where('consent_basis', 'opt_out')->orderBy('key')->pluck('key')->all());
        $this->assertSame(['draft', 'draft'], EngagementCampaign::pluck('status')->all(), 'nothing is sent until an admin activates it');
        foreach (StarterContent::templates() as $starter) {
            $template = EngagementTemplate::where('name', $starter['name'])->firstOrFail();
            $this->assertEqualsCanonicalizing(['en', 'ar'], $template->contents->whereNotNull('content')->pluck('locale')->all());
        }
        // Re-running the seed keeps what is there (no duplicates).
        (require database_path('migrations/2026_12_03_100100_seed_platform_engagement_starter_content.php'))->up();
        $this->assertSame(2, EngagementCampaign::count());
        $this->assertSame(2, EngagementTemplate::count());
    }

    // ── Scheduling ──────────────────────────────────────────────────────────

    public function test_weekly_campaign_sends_once_per_week_at_its_day_and_time(): void
    {
        $campaign = $this->activate($this->weekly());
        $this->assertTrue(CarbonImmutable::parse('2026-12-06 09:00', self::TZ)->equalTo($campaign->next_run_at), 'next Sunday 09:00 Riyadh');

        $this->at('2026-12-06 08:59');
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));

        foreach (['2026-12-06 09:00', '2026-12-06 09:01', '2026-12-06 12:00', '2026-12-07 09:00'] as $tick) {
            $this->at($tick);
            $this->runScheduler();
        }
        $this->assertSame(1, $this->sentTo($this->owner), 'one email for the week, however often the scheduler runs');

        $this->at('2026-12-13 09:00');
        $this->runScheduler();
        $this->assertSame(2, $this->sentTo($this->owner));
        $this->assertSame(['campaign:'.$campaign->id.'|2026-W49', 'campaign:'.$campaign->id.'|2026-W50'], EngagementExecution::orderBy('id')->pluck('run_key')->all());
        $this->assertSame(['completed', 'completed'], EngagementExecution::orderBy('id')->pluck('status')->all());
        $this->assertTrue(CarbonImmutable::parse('2026-12-20 09:00', self::TZ)->equalTo($campaign->fresh()->next_run_at));
    }

    public function test_selected_days_time_and_timezone_are_respected(): void
    {
        $schedule = app(ScheduleCalculator::class);
        $campaign = $this->campaignFor('{"type":"weekly","days":[1,3],"time":"14:30"}');
        $runs = array_map(fn ($o) => $o->format('D Y-m-d H:i e'), $schedule->upcoming($campaign, 4));
        $this->assertSame(['Mon 2026-12-07 14:30 Asia/Riyadh', 'Wed 2026-12-09 14:30 Asia/Riyadh', 'Mon 2026-12-14 14:30 Asia/Riyadh', 'Wed 2026-12-16 14:30 Asia/Riyadh'], $runs);
        $this->assertNotSame($schedule->runKey($campaign, $schedule->upcoming($campaign, 1)[0]), $schedule->runKey($campaign, $schedule->upcoming($campaign, 2)[1]), 'two days in a week are two runs');

        // Riyadh 09:00 is 06:00 UTC.
        $this->assertSame('2026-12-06 06:00', $schedule->dueAt($this->campaignFor('{"type":"weekly","days":[0],"time":"09:00"}'), CarbonImmutable::parse('2026-12-06 09:00', self::TZ))->utc()->format('Y-m-d H:i'));

        // "Each person's own time": 09:00 in Dubai is an hour before 09:00 in Riyadh.
        $local = $this->campaignFor('{"type":"weekly","days":[0],"time":"09:00"}', ['send_mode' => 'recipient_local']);
        $occurrence = CarbonImmutable::parse('2026-12-06 09:00', self::TZ);
        $this->assertSame('2026-12-06 05:00', $schedule->sendTimeFor($local, $occurrence, 'Asia/Dubai')->utc()->format('Y-m-d H:i'));
        $this->assertSame('2026-12-06 06:00', $schedule->sendTimeFor($local, $occurrence, 'Not/AZone')->utc()->format('Y-m-d H:i'), 'unknown timezone falls back to the campaign\'s');
    }

    public function test_monthly_first_and_last_day_including_february_and_leap_years(): void
    {
        $schedule = app(ScheduleCalculator::class);
        $from = CarbonImmutable::parse('2027-01-15 12:00', self::TZ);
        $days = fn (string $json, $after = null) => array_map(fn ($o) => $o->format('Y-m-d H:i'), $schedule->upcoming($this->campaignFor($json), 4, $after ?? $from));

        $this->assertSame(['2027-02-01 09:00', '2027-03-01 09:00', '2027-04-01 09:00', '2027-05-01 09:00'], $days('{"type":"monthly","day":"first","time":"09:00"}'));
        $this->assertSame(['2027-01-31 09:00', '2027-02-28 09:00', '2027-03-31 09:00', '2027-04-30 09:00'], $days('{"type":"monthly","day":"last","time":"09:00"}'));
        $this->assertSame(['2028-01-31 09:00', '2028-02-29 09:00', '2028-03-31 09:00', '2028-04-30 09:00'], $days('{"type":"monthly","day":"last","time":"09:00"}', CarbonImmutable::parse('2028-01-02', self::TZ)), 'leap year');
        $this->assertSame(['2027-01-31 09:00', '2027-02-28 09:00', '2027-03-31 09:00', '2027-04-30 09:00'], $days('{"type":"monthly","day":31,"time":"09:00"}'), 'a day the month lacks means its last day');
        $this->assertStringEndsWith('|2027-02', $schedule->runKey($this->campaignFor('{"type":"monthly","day":"first","time":"09:00"}'), CarbonImmutable::parse('2027-02-01 09:00', self::TZ)));

        // The real campaign: activated in December, first run 1 January, then 1 February.
        $campaign = $this->activate($this->monthly());
        $this->at('2027-01-01 09:00');
        $this->runScheduler();
        $this->at('2027-01-20 09:00');
        $this->runScheduler();
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertTrue(CarbonImmutable::parse('2027-02-01 09:00', self::TZ)->equalTo($campaign->fresh()->next_run_at));
    }

    public function test_draft_paused_archived_and_expired_campaigns_do_not_send(): void
    {
        // Draft (never activated).
        $this->at('2026-12-06 09:00');
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));

        // Paused before its time; resuming later skips the past run (never sent late).
        $this->at('2026-12-07 10:00');
        $campaign = $this->activate($this->weekly());
        app(CampaignRunner::class)->pause($campaign, $this->superAdmin);
        $this->at('2026-12-13 09:00');
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));
        $this->at('2026-12-14 10:00');
        $campaign = $this->activate($campaign);
        $this->assertTrue(CarbonImmutable::parse('2026-12-20 09:00', self::TZ)->equalTo($campaign->next_run_at));

        // Archived.
        app(CampaignRunner::class)->archive($campaign, $this->superAdmin);
        $this->at('2026-12-20 09:00');
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));
        $this->assertSame(0, EngagementExecution::count());

        // Expired: an end date in the past can't be activated, and an active campaign completes after its last run.
        $monthly = $this->monthly();
        $monthly->forceFill(['ends_at' => now()->subDay()])->save();
        try {
            $this->activate($monthly);
            $this->fail('an expired campaign was activated');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(__('engagement.errors.no_future_run'), json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
        }
        $monthly = $this->activate($monthly, ['ends_at' => CarbonImmutable::parse('2027-01-15', self::TZ)]);
        $this->at('2027-01-01 09:00');
        $this->runScheduler();
        $this->assertSame('completed', $monthly->fresh()->status);
        $this->at('2027-02-01 09:00');
        $this->runScheduler();
        $this->assertSame(1, $this->sentTo($this->owner));
    }

    public function test_a_run_missed_beyond_the_catch_up_window_is_recorded_and_never_sent_late(): void
    {
        $campaign = $this->activate($this->weekly(), ['catch_up_hours' => 6]);
        $this->at('2026-12-06 15:01'); // the server was down from 09:00 to 15:01
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));
        $this->assertSame('missed', EngagementExecution::firstOrFail()->status);

        $this->at('2026-12-13 14:00'); // inside the window
        $this->runScheduler();
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertTrue(CarbonImmutable::parse('2026-12-20 09:00', self::TZ)->equalTo($campaign->fresh()->next_run_at));
    }

    // ── Duplicate protection ───────────────────────────────────────────────

    public function test_overlapping_schedulers_and_retried_jobs_never_send_twice(): void
    {
        $runner = app(CampaignRunner::class);
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $now = CarbonImmutable::now();

        // Two schedulers see the same due campaign: only one moves next_run_at on and starts the run.
        $campaign = $this->weekly();
        $stale = clone $campaign;
        $runner->startDue($now);
        $runner->startDue($now);
        $this->assertSame(1, EngagementExecution::count());
        // The same period can't get a second run, even from a stale copy of the campaign.
        DB::table('engagement_executions')->insertOrIgnore([['engagement_campaign_id' => $stale->id, 'run_key' => 'campaign:'.$stale->id.'|2026-W49', 'trigger' => 'schedule', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]]);
        $this->assertSame(1, EngagementExecution::count());

        $execution = EngagementExecution::firstOrFail();
        $runner->resolve($execution->id);
        $runner->resolve($execution->id);
        $this->assertSame(1, EngagementDelivery::count());

        $delivery = EngagementDelivery::firstOrFail();
        $runner->send($delivery->id);
        $runner->send($delivery->id); // a retried job
        (new \App\Jobs\PlatformEngagement\SendEngagementEmail($delivery->id))->handle($runner);
        $runner->dispatchDue();
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertSame('sent', $delivery->fresh()->status);
        $this->assertSame(1, $delivery->fresh()->attempts);
    }

    public function test_a_send_interrupted_half_way_is_never_retried_and_mail_errors_retry_then_fail(): void
    {
        $runner = app(CampaignRunner::class);
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $runner->startDue();
        $delivery = EngagementDelivery::firstOrFail();

        // A worker died after claiming the row: it may have gone out, so it is failed, not re-sent.
        $delivery->forceFill(['status' => 'sending'])->save();
        DB::table('engagement_deliveries')->where('id', $delivery->id)->update(['updated_at' => now()->subHours(2)]);
        $runner->finalize();
        $this->assertSame(['failed', 'interrupted'], [$delivery->fresh()->status, $delivery->fresh()->reason]);
        $runner->dispatchDue();
        $this->assertSame(0, $this->sentTo($this->owner));

        // The mail server refuses: retried later, then failed after the configured attempts.
        $delivery->forceFill(['status' => 'queued', 'reason' => null, 'attempts' => 0])->save();
        Mail::shouldReceive('mailer')->andReturn(new class
        {
            public function to($to)
            {
                return $this;
            }

            public function send($mail)
            {
                throw new \RuntimeException('550 mailbox unavailable');
            }
        });
        $this->assertSame('queued', $runner->send($delivery->id));
        $this->assertSame('queued', $runner->send($delivery->id));
        $this->assertSame('failed', $runner->send($delivery->id));
        $this->assertSame(['failed', 'send_error', 3], [$delivery->fresh()->status, $delivery->fresh()->reason, $delivery->fresh()->attempts]);
    }

    public function test_one_email_per_person_even_when_they_are_both_an_owner_and_a_team_member(): void
    {
        // Omar runs his own workspace and is also on Rawda's team.
        $this->admin->assignRole('seller');
        $workspace = User::factory()->create(['name' => 'Rawda Store', 'email' => 'store@example.com', 'workspace_owner_id' => $this->owner->id]);
        $workspace->assignRole('seller');
        $this->activate($this->weekly(), ['recipient_mode' => 'owners_and_team']);
        $this->at('2026-12-06 09:00');
        $this->runScheduler();

        $this->assertSame(1, $this->sentTo($this->admin));
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertSame(1, $this->sentTo($this->publisher));
        $this->assertSame(0, $this->sentTo($workspace), 'workspace accounts are not people');
        $this->assertSame(0, $this->sentTo($this->superAdmin), 'staff never receive campaigns');
        $this->assertSame(4, EngagementDelivery::count());

        // Owners only: team members are left out.
        $this->assertSame(2, app(\App\Services\PlatformEngagement\AudienceResolver::class)->estimate($this->monthly())['eligible']);
    }

    public function test_frequency_caps_limit_engagement_emails_per_person(): void
    {
        EngagementSettings::save(['cap_per_day' => 1, 'cap_per_week' => 3] + EngagementSettings::all());
        $this->activate($this->weekly());
        $monthly = $this->monthly();
        $this->activate($monthly, ['schedule' => ['type' => 'once', 'at' => '2026-12-06 09:00']]);
        $this->at('2026-12-06 09:00');
        $this->runScheduler();
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertSame(['frequency_cap_day'], EngagementDelivery::where('status', 'skipped')->pluck('reason')->all());

        // An essential announcement may ignore the limit (consent still applies).
        $extra = tap($monthly->fresh()->replicate()->fill(['name' => 'Essential'])->forceFill(['status' => 'draft', 'next_run_at' => null, 'ignore_caps' => true, 'schedule' => ['type' => 'once', 'at' => '2026-12-06 10:00']]))->save();
        $extra = $this->activate($extra);
        $this->at('2026-12-06 10:00');
        $this->runScheduler();
        $this->assertSame(2, $this->sentTo($this->owner));
        $this->assertSame('active', $this->weekly()->status);
        $this->assertSame('completed', $extra->fresh()->status);
    }

    // ── Consent ─────────────────────────────────────────────────────────────

    public function test_unsubscribe_applies_to_one_category_only_and_one_click_needs_no_login(): void
    {
        $weeklyCategory = $this->weekly()->category;
        // RFC 8058 one-click: a POST to the signed link, no session or CSRF token.
        $this->post(PreferenceService::unsubscribeUrl($this->owner, $weeklyCategory))->assertOk();
        $this->assertFalse(app(PreferenceService::class)->allows($this->owner, $weeklyCategory));
        $this->get(PreferenceService::unsubscribeUrl($this->owner, $weeklyCategory).'x')->assertForbidden();

        $this->activate($this->weekly());
        $this->activate($this->monthly(), ['schedule' => ['type' => 'once', 'at' => '2026-12-07 09:00']]);
        $this->at('2026-12-06 09:00');
        $this->runScheduler();
        $this->at('2026-12-07 09:00');
        $this->runScheduler();

        $this->assertSame(1, $this->sentTo($this->owner), 'still receives the monthly category');
        $this->assertSame('unsubscribed', EngagementDelivery::where('engagement_campaign_id', $this->weekly()->id)->value('reason'));

        // Opt-in categories reach only people who agreed.
        $promotions = EngagementCategory::where('key', 'promotions')->firstOrFail();
        $this->assertSame('no_consent', app(PreferenceService::class)->blockReason($this->owner, $promotions, null));
        $this->owner->forceFill(['marketing_opt_in_at' => now()])->save();
        $this->assertNull(app(PreferenceService::class)->blockReason($this->owner->fresh(), $promotions, null));

        // The preference centre (signed link) saves choices per category.
        $this->post(PreferenceService::preferencesUrl($this->owner), ['categories' => ['weekly_growth', 'promotions']])->assertOk()->assertSee(__('engagement.public.saved'));
        $this->assertTrue(app(PreferenceService::class)->allows($this->owner, $weeklyCategory));
        $this->assertFalse(app(PreferenceService::class)->allows($this->owner, $this->monthly()->category));
        $this->get(PreferenceService::preferencesUrl($this->owner).'&lang=ar')->assertOk()->assertSee('تفضيلات البريد');
    }

    public function test_bounced_complained_and_blocked_addresses_are_excluded_even_after_the_run_started(): void
    {
        EmailSuppression::add($this->owner->email, 'bounce', 'test');
        $this->activate($this->weekly(), ['recipient_mode' => 'owners_and_team']);
        $this->at('2026-12-06 09:00');
        app(CampaignRunner::class)->startDue();
        $this->assertSame('suppressed', EngagementDelivery::where('user_id', $this->owner->id)->value('reason'));

        // Complained between resolving and sending: re-checked right before the send.
        $publisher = EngagementDelivery::where('user_id', $this->publisher->id)->firstOrFail();
        $this->assertSame('queued', $publisher->status);
        EmailSuppression::add($this->publisher->email, 'complaint', 'test');
        app(CampaignRunner::class)->dispatchDue();
        $this->assertSame(['skipped', 'suppressed'], [$publisher->fresh()->status, $publisher->fresh()->reason]);
        $this->assertSame(0, $this->sentTo($this->owner) + $this->sentTo($this->publisher));
        $this->assertSame(1, $this->sentTo($this->admin));
    }

    // ── Content ─────────────────────────────────────────────────────────────

    public function test_arabic_recipients_get_the_arabic_right_to_left_version_with_their_own_figures(): void
    {
        $this->owner->forceFill(['locale' => 'ar'])->save();
        DB::table('posts')->insert([
            ['user_id' => $this->owner->id, 'status' => 'published', 'published_at' => now()->addDays(1), 'schedule_mode' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->owner->id, 'status' => 'completed', 'published_at' => now()->addDays(2), 'schedule_mode' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $this->runScheduler();

        Mail::assertSent(EngagementMail::class, function (EngagementMail $mail) {
            $html = $mail->render();

            return $mail->hasTo($this->owner->email)
                && str_contains($mail->envelope()->subject, 'أسبوعك القادم')
                && str_contains($html, 'dir="rtl"')
                && str_contains($html, 'المنشورات المنشورة (آخر 7 أيام)')
                && str_contains($html, 'لا توجد منشورات مجدولة') // nothing scheduled: the reminder shows
                && str_contains($mail->headers()->text['List-Unsubscribe'] ?? '', '/engagement/unsubscribe/')
                && ($mail->headers()->text['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click';
        });
        $this->assertSame('ar', EngagementDelivery::firstOrFail()->locale);
    }

    public function test_falls_back_to_the_fallback_language_and_hides_sections_without_data(): void
    {
        $this->owner->forceFill(['locale' => 'ar'])->save();
        $template = $this->weekly()->template;
        EngagementTemplateContent::where('engagement_template_id', $template->id)->where('locale', 'ar')->delete();
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $this->runScheduler();

        Mail::assertSent(EngagementMail::class, function (EngagementMail $mail) {
            $html = $mail->render();

            return str_contains($mail->envelope()->subject, 'Your week ahead')
                && str_contains($html, 'dir="ltr"')
                && ! str_contains($html, 'Posts published (last 7 days)') // no posts: the figures card is hidden
                && str_contains($html, 'Nothing is scheduled for the next 7 days');
        });
        $this->assertSame('en', EngagementDelivery::firstOrFail()->locale);
    }

    public function test_unknown_variables_unsafe_links_and_bad_conditions_are_rejected(): void
    {
        $template = $this->weekly()->template;
        $content = StarterContent::templates()['weekly_growth']['content']['en'];
        $url = route('admin.platform-engagement.templates.publish', ['template' => $template, 'locale' => 'en']);
        $this->actingAs($this->superAdmin);

        $this->postJson($url, ['subject' => 'Hi {{ api_token }}'] + $content)->assertJsonValidationErrors('variables');
        $this->postJson($url, ['cta_url' => 'http://evil.test/x'] + $content)->assertJsonValidationErrors('urls');
        $this->postJson($url, ['cta_url' => 'javascript:alert(1)'] + $content)->assertStatus(422);
        $bad = $content;
        $bad['blocks'][1]['show_if'] = ['var' => 'password', 'op' => 'filled'];
        $this->postJson($url, $bad)->assertJsonValidationErrors('blocks');
        $bad['blocks'][1]['show_if'] = ['var' => 'posts_published_last_7_days', 'op' => 'exec'];
        $this->postJson($url, $bad)->assertJsonValidationErrors('blocks');
        $this->assertSame(1, EngagementTemplateContent::where('engagement_template_id', $template->id)->where('locale', 'en')->value('version'), 'nothing was published');
    }

    public function test_blade_and_php_in_template_content_are_never_executed(): void
    {
        $template = $this->weekly()->template;
        $content = StarterContent::templates()['weekly_growth']['content']['en'];
        $content['subject'] = 'Hello @php echo "PWNED"; @endphp {!! phpinfo() !!}';
        $content['blocks'] = [
            ['type' => 'text', 'text' => '<?php echo "PWNED"; ?> @if(true) X @endif {{ first_name }}'],
            ['type' => 'html', 'html' => '<p>Safe</p><script>alert("PWNED")</script><img src="https://x.test/a.png" onerror="alert(1)">'],
        ];
        $comment = $content;
        $comment['blocks'][0]['text'] .= ' {{-- comment --}}';
        $this->assertThrows(fn () => app(EngagementTemplates::class)->validate($comment), ValidationException::class);
        app(EngagementTemplates::class)->publish($template, 'en', $content, $this->superAdmin);
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $this->runScheduler();

        Mail::assertSent(EngagementMail::class, function (EngagementMail $mail) {
            $html = $mail->render();

            return str_contains($mail->envelope()->subject, '@php echo')
                && ! str_contains($html, '<script')
                && ! str_contains($html, 'onerror')
                && ! str_contains($html, 'phpinfo</')
                && str_contains($html, 'Rawda')
                && str_contains($html, '@if(true)');
        });
    }

    // ── Access, isolation, transactional email ─────────────────────────────

    public function test_only_super_administrators_can_reach_engagement_screens_and_actions(): void
    {
        $support = User::factory()->create();
        $support->assignRole('customer_support');
        $campaign = $this->weekly();
        $template = $campaign->template;
        // A team member who hasn't picked a workspace is sent to /workspaces by the app's existing middleware
        // (same as the transactional email screens); everyone else gets 403. Nobody reaches the controllers.
        foreach ([[$this->owner, 403], [$support, 403], [$this->admin, 302]] as [$user, $status]) {
            $this->actingAs($user);
            $this->get(route('admin.platform-engagement.overview'))->assertStatus($status);
            $this->get(route('admin.platform-engagement.campaigns.index'))->assertStatus($status);
            $this->get(route('admin.platform-engagement.campaigns.dry-run', $campaign))->assertStatus($status);
            $this->post(route('admin.platform-engagement.campaigns.activate', $campaign))->assertStatus($status);
            $this->post(route('admin.platform-engagement.campaigns.run-now', $campaign), ['confirm_count' => 1])->assertStatus($status);
            $this->post(route('admin.platform-engagement.templates.publish', ['template' => $template, 'locale' => 'en']), [])->assertStatus($status);
            $this->put(route('admin.platform-engagement.settings.update'), [])->assertStatus($status);
        }
        $this->assertSame('draft', $campaign->fresh()->status);
        $this->assertSame(0, EngagementExecution::count());
    }

    public function test_admin_screens_render_and_the_dry_run_sends_and_stores_nothing(): void
    {
        $this->actingAs($this->superAdmin);
        $campaign = $this->weekly();
        $template = $campaign->template;
        foreach ([
            route('admin.platform-engagement.overview'), route('admin.platform-engagement.campaigns.index'), route('admin.platform-engagement.campaigns.create'),
            route('admin.platform-engagement.campaigns.show', $campaign), route('admin.platform-engagement.campaigns.edit', $campaign),
            route('admin.platform-engagement.templates.index'), route('admin.platform-engagement.templates.edit', ['template' => $template, 'locale' => 'ar']),
            route('admin.platform-engagement.audience'), route('admin.platform-engagement.settings'), route('admin.platform-engagement.executions.index'),
        ] as $url) {
            $this->get($url)->assertOk();
        }

        $tables = ['engagement_executions', 'engagement_deliveries', 'engagement_preferences'];
        $this->get(route('admin.platform-engagement.campaigns.dry-run', ['campaign' => $campaign, 'at' => '2027-01-03 09:00']))
            ->assertOk()->assertSee('2026-W53')->assertSee($this->owner->email)->assertSee('Your week ahead');
        foreach ($tables as $table) {
            $this->assertSame(0, DB::table($table)->count(), "$table was written by a dry run");
        }
        Mail::assertNothingSent();

        // Run now: active campaigns only, with the confirmed count.
        $this->post(route('admin.platform-engagement.campaigns.run-now', $campaign), ['confirm_count' => 1])->assertStatus(422);
        $this->activate($campaign);
        $this->post(route('admin.platform-engagement.campaigns.run-now', $campaign))->assertSessionHasErrors('confirm_count');
        $this->post(route('admin.platform-engagement.campaigns.run-now', $campaign), ['confirm_count' => 1])->assertRedirect();
        $this->runScheduler();
        $this->assertSame(1, $this->sentTo($this->owner));
        $this->assertSame('manual', EngagementExecution::firstOrFail()->trigger);
        $this->get(route('admin.platform-engagement.executions.show', EngagementExecution::firstOrFail()))->assertOk()->assertSee($this->owner->email);
    }

    public function test_campaign_can_be_created_from_the_form_as_a_draft(): void
    {
        $this->actingAs($this->superAdmin)->post(route('admin.platform-engagement.campaigns.store'), [
            'name' => 'Tuesday tips', 'engagement_category_id' => EngagementCategory::where('key', 'business_tips')->value('id'),
            'engagement_template_id' => $this->weekly()->engagement_template_id, 'recipient_mode' => 'owners',
            'audience' => ['plan' => 'all', 'active_within_days' => '30', 'bogus' => 'DROP TABLE users'],
            'schedule' => ['type' => 'weekly', 'days' => ['2'], 'time' => '11:00', 'every' => '', 'at' => ''],
            'timezone' => self::TZ, 'send_mode' => 'campaign_time', 'default_locale' => 'ar', 'catch_up_hours' => 6,
        ])->assertRedirect();
        $campaign = EngagementCampaign::where('name', 'Tuesday tips')->firstOrFail();
        $this->assertSame('draft', $campaign->status);
        $this->assertSame(['plan' => 'all', 'active_within_days' => 30], $campaign->audience);
        $this->assertSame(['type' => 'weekly', 'days' => [2], 'time' => '11:00'], $campaign->schedule);
        $this->assertNull($campaign->next_run_at);
    }

    public function test_business_figures_come_only_from_the_recipients_own_accounts(): void
    {
        $this->admin->assignRole('seller'); // another customer
        $workspace = User::factory()->create(['email' => 'store@example.com', 'workspace_owner_id' => $this->owner->id]);
        $post = fn ($userId, $status, $at, $field = 'published_at') => ['user_id' => $userId, 'status' => $status, $field => $at, 'schedule_mode' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('posts')->insert([
            $post($this->owner->id, 'published', now()->addDays(1)) + ['schedule_at' => null],
            $post($workspace->id, 'published', now()->addDays(2)) + ['schedule_at' => null],
            $post($this->admin->id, 'published', now()->addDays(2)) + ['schedule_at' => null],
            $post($this->admin->id, 'published', now()->addDays(2)) + ['schedule_at' => null],
            $post($this->admin->id, 'published', now()->addDays(2)) + ['schedule_at' => null],
            $post($this->admin->id, 'scheduled', now()->addDays(4), 'schedule_at') + ['published_at' => null],
        ]);
        $vars = fn (User $u) => app(\App\Services\PlatformEngagement\VariableRegistry::class)->values($u, $this->weekly(), 'en', CarbonImmutable::parse('2026-12-06 09:00', self::TZ));

        $this->assertSame(['2', '0'], [$vars($this->owner)['posts_published_last_7_days'], $vars($this->owner)['scheduled_posts_next_7_days']], 'own account plus own workspaces');
        $this->assertSame(['3', '1'], [$vars($this->admin)['posts_published_last_7_days'], $vars($this->admin)['scheduled_posts_next_7_days']]);
        $this->assertSame('', $vars($this->publisher)['posts_published_last_7_days'], 'team members don\'t get an owner\'s figures');
        $this->assertStringContainsString('/engagement/unsubscribe/'.$this->owner->id.'/weekly_growth', $vars($this->owner)['unsubscribe_url']);
    }

    public function test_transactional_emails_are_unaffected_by_engagement_choices_and_runs(): void
    {
        foreach (EngagementCategory::all() as $category) {
            app(PreferenceService::class)->set($this->owner, $category, false, 'test');
        }
        $this->activate($this->weekly());
        $this->at('2026-12-06 09:00');
        $this->runScheduler();
        $this->assertSame(0, $this->sentTo($this->owner));
        Mail::assertNotSent(PlatformNotificationMail::class);

        Notify::event('publishing.post_failed', ['workspace' => $this->owner->id, 'dedup' => 'eng-test',
            'params' => ['platform' => 'Instagram', 'excerpt' => 'Spring offer', 'reason' => 'Bad ratio'], 'url' => '/admin/posts']);
        $this->travel(6)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();
        Mail::assertSent(PlatformNotificationMail::class, fn ($m) => $m->hasTo($this->owner->email));
    }
}

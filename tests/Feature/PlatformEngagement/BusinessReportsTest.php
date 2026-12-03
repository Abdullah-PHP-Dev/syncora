<?php

namespace Tests\Feature\PlatformEngagement;

use App\Mail\EngagementMail;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\User;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\Reports\BusinessReport;
use App\Services\PlatformEngagement\Reports\ReportPeriod;
use App\Services\PlatformEngagement\StarterContent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\PlatformEngagement\Concerns\CreatesEngagementTables;
use Tests\TestCase;

/**
 * Platform Engagement, Phase 2: personalized business reports. Figures come only from the
 * recipient's own accounts, are never estimated (unknown = empty), and a report with nothing
 * to report is skipped. Rawda (owner) has a workspace; Omar is another customer.
 */
class BusinessReportsTest extends TestCase
{
    use CreatesEngagementTables;

    private const TZ = 'Asia/Riyadh';

    private User $workspace;

    private User $otherWorkspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEngagementTables(reportSources: true);
        $this->admin->assignRole('seller'); // Omar: another customer (also on Rawda's team)
        $this->workspace = User::factory()->create(['name' => 'Rawda Store', 'email' => 'store@example.com', 'workspace_owner_id' => $this->owner->id]);
        $this->otherWorkspace = User::factory()->create(['name' => 'Omar Shop', 'email' => 'shop@example.com', 'workspace_owner_id' => $this->admin->id]);
    }

    private function summary(): EngagementCampaign
    {
        return EngagementCampaign::where('name', 'Monthly Business Performance Summary')->firstOrFail();
    }

    private function riyadh(string $wallClock): string
    {
        return CarbonImmutable::parse($wallClock, self::TZ)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function publishedPost(int $userId, string $publishedAt, array $figures = [], string $status = 'completed'): void
    {
        DB::table('posts')->insert($figures + ['user_id' => $userId, 'status' => $status, 'published_at' => $this->riyadh($publishedAt), 'schedule_mode' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function scheduled(int $userId, string $at): void
    {
        DB::table('posts')->insert(['user_id' => $userId, 'status' => 'pending', 'schedule_at' => $this->riyadh($at), 'schedule_mode' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function crm(string $table, int $workspaceId, array $row): void
    {
        DB::table($table)->insert($row + ['workspace_id' => $workspaceId, 'created_at' => $this->riyadh('2026-12-10 12:00'), 'updated_at' => now()]);
    }

    /** Figures for $person as the summary would show them on 3 January 2027 (covering December 2026). */
    private function figures(User $person, string $locale = 'en', ?EngagementCampaign $campaign = null): array
    {
        return app(BusinessReport::class)->values($person, $campaign ?? $this->summary(), CarbonImmutable::parse('2027-01-03 10:00', self::TZ), $locale);
    }

    /** Rawda: activity in her own account and her workspace; Omar: more activity in his. Plus deleted rows. */
    private function seedTwoCustomers(): void
    {
        $this->publishedPost($this->owner->id, '2026-12-05 12:00', ['likes' => 10, 'comments' => 2, 'views' => 100]);
        $this->publishedPost($this->owner->id, '2026-12-20 12:00', ['likes' => 5]);
        $this->publishedPost($this->workspace->id, '2026-12-10 12:00', ['likes' => 3]);
        $this->publishedPost($this->owner->id, '2026-12-11 12:00', ['likes' => 999], 'failed');
        foreach ([$this->admin->id, $this->admin->id, $this->otherWorkspace->id, $this->otherWorkspace->id] as $id) {
            $this->publishedPost($id, '2026-12-15 12:00', ['likes' => 500, 'views' => 9000]);
        }
        $this->scheduled($this->workspace->id, '2027-01-08 09:00');
        $this->scheduled($this->admin->id, '2027-01-05 09:00');

        DB::table('social_accounts')->insert([
            ['user_id' => $this->owner->id, 'is_token_valid' => true], ['user_id' => $this->workspace->id, 'is_token_valid' => true],
            ['user_id' => $this->workspace->id, 'is_token_valid' => false], ['user_id' => $this->admin->id, 'is_token_valid' => true],
            ['user_id' => $this->otherWorkspace->id, 'is_token_valid' => true],
        ]);

        $this->crm('crm_leads', $this->owner->id, []);
        $this->crm('crm_leads', $this->owner->id, []);
        $this->crm('crm_leads', $this->workspace->id, []);
        $this->crm('crm_leads', $this->owner->id, ['deleted_at' => now()]);
        $this->crm('crm_leads', $this->admin->id, []);
        $this->crm('crm_leads', $this->otherWorkspace->id, []);

        $this->crm('crm_deals', $this->owner->id, ['status' => 'open', 'value' => 700, 'currency' => 'SAR']);
        $this->crm('crm_deals', $this->owner->id, ['status' => 'won', 'value' => 1500, 'currency' => 'SAR', 'won_at' => $this->riyadh('2026-12-12 12:00')]);
        $this->crm('crm_deals', $this->workspace->id, ['status' => 'won', 'value' => 200, 'currency' => 'USD', 'won_at' => $this->riyadh('2026-12-28 12:00')]);
        $this->crm('crm_deals', $this->owner->id, ['status' => 'won', 'value' => 50000, 'currency' => 'SAR', 'won_at' => $this->riyadh('2026-12-28 12:00'), 'deleted_at' => now()]);
        $this->crm('crm_deals', $this->admin->id, ['status' => 'won', 'value' => 9999, 'currency' => 'SAR', 'won_at' => $this->riyadh('2026-12-28 12:00')]);

        $this->crm('crm_activities', $this->owner->id, ['completed_at' => $this->riyadh('2026-12-14 12:00')]);
        $this->crm('crm_activities', $this->workspace->id, ['completed_at' => $this->riyadh('2026-12-15 12:00')]);
        $this->crm('crm_activities', $this->owner->id, ['due_at' => $this->riyadh('2027-01-06 12:00')]);
        $this->crm('crm_activities', $this->owner->id, ['due_at' => $this->riyadh('2027-02-06 12:00')]);
        $this->crm('crm_activities', $this->admin->id, ['completed_at' => $this->riyadh('2026-12-14 12:00')]);
    }

    public function test_figures_come_only_from_the_recipients_own_account_and_workspaces(): void
    {
        $this->seedTwoCustomers();

        $this->assertSame([
            'posts_published' => '3', 'scheduled_posts' => '1', 'total_engagements' => '20', 'total_views' => '100', 'total_reach' => '',
            'connected_accounts' => '2', 'leads_generated' => '3', 'deals_created' => '3', 'deals_won' => '2', 'deals_won_value' => '1,500 SAR + 200 USD',
            'open_deals' => '1', 'crm_activities_completed' => '2', 'crm_tasks_due' => '1', 'crm_updates' => '8',
        ], array_intersect_key($this->figures($this->owner), array_flip(['posts_published', 'scheduled_posts', 'total_engagements', 'total_views', 'total_reach',
            'connected_accounts', 'leads_generated', 'deals_created', 'deals_won', 'deals_won_value', 'open_deals', 'crm_activities_completed', 'crm_tasks_due', 'crm_updates'])));

        $omar = $this->figures($this->admin);
        $this->assertSame(['4', '2,000', '36,000', '2', '2', '9,999 SAR'], [$omar['posts_published'], $omar['total_engagements'], $omar['total_views'], $omar['connected_accounts'], $omar['leads_generated'], $omar['deals_won_value']]);

        // Not account owners: a team member, a workspace row - nothing at all, never someone else's figures.
        foreach ([$this->publisher, $this->workspace] as $nobody) {
            $values = $this->figures($nobody);
            unset($values['report_period_label']);
            $this->assertSame([], array_filter($values, fn ($v) => $v !== ''), $nobody->email.' got figures');
        }
    }

    public function test_the_report_period_follows_the_campaign_timezone_and_schedule(): void
    {
        $this->publishedPost($this->owner->id, '2026-11-30 23:30'); // November in Riyadh (20:30 UTC)
        $this->publishedPost($this->owner->id, '2026-12-01 00:10'); // December in Riyadh, still 30 November in UTC
        $this->publishedPost($this->owner->id, '2026-12-31 23:59');
        $this->publishedPost($this->owner->id, '2027-01-01 00:00');
        $this->assertSame('2', $this->figures($this->owner)['posts_published']);
        $this->assertSame('December 2026', $this->figures($this->owner)['report_period_label']);
        $this->assertSame('ديسمبر 2026', $this->figures($this->owner, 'ar')['report_period_label']);

        $weekly = EngagementCampaign::where('name', 'Weekly Growth (Sunday)')->firstOrFail();
        $period = ReportPeriod::for($weekly, CarbonImmutable::parse('2026-12-06 09:00', self::TZ));
        $this->assertSame(['previous_7_days', '2026-11-29 09:00', '2026-12-06 08:59'], [$period->type, $period->from->format('Y-m-d H:i'), $period->to->format('Y-m-d H:i')]);
        $this->assertSame('29 Nov – 6 Dec 2026', $period->label('en'));
        $weekly->report_period = 'previous_month';
        $this->assertSame('previous_month', ReportPeriod::resolveType($weekly));
        $this->assertSame('previous_30_days', ReportPeriod::resolveType(new EngagementCampaign(['schedule' => ['type' => 'once', 'at' => '2027-01-01 09:00']])));
    }

    public function test_unknown_figures_are_empty_never_zero_or_estimated(): void
    {
        $this->publishedPost($this->owner->id, '2026-12-05 12:00'); // the platforms haven't reported anything yet
        $values = $this->figures($this->owner);
        $this->assertSame(['1', '', '', '', '', '0', '0'], [$values['posts_published'], $values['total_engagements'], $values['total_views'], $values['total_reach'], $values['deals_won_value'], $values['leads_generated'], $values['connected_accounts']]);

        // No CRM in this installation: CRM figures are empty, not 0.
        Schema::drop('crm_activities');
        $this->assertSame('', $this->figures($this->admin)['leads_generated']);
    }

    public function test_monthly_summary_sends_each_owner_their_own_report_and_skips_owners_with_nothing_to_report(): void
    {
        $this->seedTwoCustomers();
        $noor = User::factory()->create(['name' => 'Noor', 'email' => 'noor@example.com']);
        $noor->assignRole('seller');
        $this->publishedPost($noor->id, '2026-12-09 12:00'); // posts only: no CRM, no synced figures
        $quiet = User::factory()->create(['name' => 'Huda', 'email' => 'huda@example.com']);
        $quiet->assignRole('seller');
        DB::table('social_accounts')->insert(['user_id' => $quiet->id, 'is_token_valid' => true]); // connected, but did nothing

        $campaign = app(CampaignRunner::class)->activate($this->summary(), $this->superAdmin);
        $this->assertTrue(CarbonImmutable::parse('2027-01-03 10:00', self::TZ)->equalTo($campaign->next_run_at));
        $this->travelTo(CarbonImmutable::parse('2027-01-03 10:00', self::TZ));
        $this->artisan('engagement:run')->assertSuccessful();

        $mail = fn (User $to) => Mail::sent(EngagementMail::class, fn ($m) => $m->hasTo($to->email))->first();
        $rawda = $mail($this->owner)->render();
        $this->assertSame('Your December 2026 performance summary, Rawda', $mail($this->owner)->envelope()->subject);
        foreach (['Posts published', 'Customers and sales', '1,500 SAR + 200 USD', 'CRM tasks due this week'] as $text) {
            $this->assertStringContainsString($text, $rawda);
        }
        $this->assertMatchesRegularExpression('/Engagements \(likes, comments, shares, saves\).{0,400}?>\s*20\s*</s', $rawda);
        $this->assertStringNotContainsString('Reach', $rawda, 'no reach reported: the row is left out');
        $this->assertStringNotContainsString('9,999', $rawda);
        $this->assertStringNotContainsString('You didn&#039;t publish', $rawda);
        $this->assertStringContainsString('9,999 SAR', $mail($this->admin)->render());

        $noorHtml = $mail($noor)->render();
        $this->assertStringContainsString('Posts published', $noorHtml);
        $this->assertStringNotContainsString('Engagements', $noorHtml, 'not synced yet: no engagement row');
        $this->assertStringNotContainsString('Customers and sales', $noorHtml);

        $this->assertNull($mail($quiet));
        $this->assertSame(['skipped', 'no_report_data'], array_values(EngagementDelivery::where('user_id', $quiet->id)->first(['status', 'reason'])->only(['status', 'reason'])));
        $this->assertSame(3, Mail::sent(EngagementMail::class)->count());
    }

    public function test_the_arabic_summary_is_right_to_left_with_the_same_figures(): void
    {
        $this->seedTwoCustomers();
        $this->owner->forceFill(['locale' => 'ar'])->save();
        app(CampaignRunner::class)->activate($this->summary(), $this->superAdmin);
        $this->travelTo(CarbonImmutable::parse('2027-01-03 10:00', self::TZ));
        $this->artisan('engagement:run')->assertSuccessful();

        $mail = Mail::sent(EngagementMail::class, fn ($m) => $m->hasTo($this->owner->email))->first();
        $html = $mail->render();
        $this->assertSame('ملخص أدائك لشهر ديسمبر 2026 يا Rawda', $mail->envelope()->subject);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('العملاء والمبيعات', $html);
        $this->assertStringContainsString('1,500 SAR + 200 USD', $html);
    }

    public function test_dry_run_shows_each_samples_figures_and_who_would_be_skipped_without_storing_anything(): void
    {
        $this->publishedPost($this->owner->id, '2026-12-05 12:00', ['likes' => 4]);
        $this->actingAs($this->superAdmin)
            ->get(route('admin.platform-engagement.campaigns.dry-run', ['campaign' => $this->summary(), 'at' => '2027-01-03 10:00']))
            ->assertOk()->assertSee('Figures (December 2026):')->assertSee('Posts published')->assertSee(__('engagement.dry_run.would_skip'))
            ->assertSee('Your December 2026 performance summary, Rawda');
        $this->assertSame(0, DB::table('engagement_executions')->count() + DB::table('engagement_deliveries')->count());
        Mail::assertNothingSent();
    }

    public function test_report_settings_are_validated_and_saved_from_the_campaign_form(): void
    {
        $campaign = $this->summary();
        $payload = [
            'name' => $campaign->name, 'engagement_category_id' => $campaign->engagement_category_id, 'engagement_template_id' => $campaign->engagement_template_id,
            'recipient_mode' => 'owners', 'audience' => ['plan' => 'all'], 'schedule' => $campaign->schedule, 'timezone' => self::TZ, 'send_mode' => 'campaign_time',
            'default_locale' => 'en', 'catch_up_hours' => 6, 'report_period' => 'previous_30_days',
        ];
        $this->actingAs($this->superAdmin);
        $this->get(route('admin.platform-engagement.campaigns.edit', $campaign))->assertOk()->assertSee('name="skip_without_data[]"', false)->assertSee(__('engagement.report_periods.previous_month'));
        $this->put(route('admin.platform-engagement.campaigns.update', $campaign), $payload + ['skip_without_data' => ['posts_published', 'api_token']])->assertSessionHasErrors('skip_without_data.1');
        $this->put(route('admin.platform-engagement.campaigns.update', $campaign), ['report_period' => 'forever'] + $payload)->assertSessionHasErrors('report_period');
        $this->put(route('admin.platform-engagement.campaigns.update', $campaign), $payload + ['skip_without_data' => ['leads_generated', 'leads_generated']])->assertRedirect();

        $campaign->refresh();
        $this->assertSame(['previous_30_days', ['leads_generated']], [$campaign->report_period, $campaign->skip_without_data]);
        $this->get(route('admin.platform-engagement.campaigns.show', $campaign))->assertOk()->assertSee(__('engagement.report_periods.previous_30_days'));
    }

    public function test_figures_are_computed_with_a_few_queries_and_cached_per_person_and_period(): void
    {
        $this->seedTwoCustomers();
        DB::enableQueryLog();
        $first = $this->figures($this->owner);
        $reportQueries = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(posts|social_accounts|crm_\w+)"/', $q['query']))->count();
        $this->assertLessThanOrEqual(10, $reportQueries, 'one recipient\'s report must stay a handful of aggregate queries');

        DB::flushQueryLog();
        $this->assertSame($first, $this->figures($this->owner));
        $this->assertSame(0, collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/from "(posts|crm_\w+)"/', $q['query']))->count(), 'second read comes from the cache');
        $this->assertNotSame($first['posts_published'], $this->figures($this->admin)['posts_published'], 'the cache is per person');
    }

    public function test_the_variable_registry_lists_sources_availability_and_who_sees_each_value(): void
    {
        $this->actingAs($this->superAdmin)->get(route('admin.platform-engagement.templates.index'))->assertOk()
            ->assertSee('{{ total_engagements }}')->assertSee('social_accounts (is_token_valid)')->assertSee(__('engagement.registry.permissions.owner'))
            ->assertSee(__('engagement.registry.availabilities.synced'));
        $template = $this->summary()->template;
        $editor = $this->get(route('admin.platform-engagement.templates.edit', ['template' => $template, 'locale' => 'en']))->assertOk();
        $editor->assertSee('deals_won_value');

        // Every starter template (Phase 1 and 2) passes the editor's checks in both languages.
        foreach (StarterContent::templates() as $starter) {
            foreach ($starter['content'] as $content) {
                $this->assertNotEmpty(app(EngagementTemplates::class)->validate($content)['blocks']);
            }
        }
    }

    public function test_the_phase_two_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $migration = require database_path('migrations/2026_12_04_100000_add_business_reports_to_platform_engagement.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('engagement_campaigns', 'report_period'));
        $this->assertFalse(collect(Schema::getIndexes('posts'))->contains(fn ($i) => $i['name'] === 'posts_user_status_published_index'));
        $this->assertSame(7, EngagementCampaign::count(), 'starter content is kept');

        $migration->up();
        $migration->up(); // re-runnable
        $this->assertTrue(Schema::hasColumn('engagement_campaigns', 'skip_without_data'));
        $this->assertSame(['posts_published', 'scheduled_posts', 'crm_updates'], $this->summary()->skip_without_data, 'a draft starter gets its report settings back');
        $this->assertSame(7, EngagementCampaign::count());
    }
}

<?php

namespace Tests\Feature\Growth;

use App\Jobs\Growth\RunGrowthStep;
use App\Models\Growth\GrowthAnalysis;
use App\Models\Growth\GrowthUsage;
use App\Services\Growth\GrowthAnalyzer;
use App\Services\Growth\GrowthPresenter;
use App\Services\Growth\GrowthScore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The analysis itself: findings, the single AI request, budgets, failures and resuming. */
class GrowthAnalysisTest extends TestCase
{
    use GrowthFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->growthSetUp();
    }

    private function statuses(GrowthAnalysis $analysis): array
    {
        return $analysis->modules->pluck('status', 'module')->all();
    }

    public function test_a_website_becomes_a_report_with_one_ai_request(): void
    {
        $this->aiKey();
        $this->fakeSite();
        $analysis = $this->analyse();

        $this->assertSame('completed', $analysis->status);
        $this->assertSame(['skipped', 'skipped'], [$this->statuses($analysis)['pagespeed'], $this->statuses($analysis)['competitors']]);
        $business = $analysis->result('discovery')['business'];
        $this->assertSame(['Acme Bakery', 'Bakery', 'Riyadh, SA', ['+966115550000']], [$business['name'], $business['type'], $business['location'], $business['phones']]);
        $this->assertCount(4, $analysis->result('website')['pages']);
        // Share buttons are not profiles.
        $this->assertSame(['instagram', 'tiktok'], array_column($analysis->result('social')['profiles'], 'platform'));
        $items = $analysis->result('products')['items'];
        $this->assertCount(5, $items);
        $this->assertSame(['Sourdough', '25 SAR'], [$items[0]['name'], $items[0]['price']]);
        $this->assertSame(['Cake 1', 'SAR 51'], [$items[1]['name'], $items[1]['price']]);

        $checks = array_column($analysis->result('seo')['checks'], null, 'key');
        $this->assertSame(['warning', 1], [$checks['description']['status'], $checks['description']['params']['bad']]);
        $this->assertSame('fail', $checks['sitemap']['status']);
        $this->assertSame('warning', $checks['image_alt']['status']);
        $this->assertSame(['https://acme.shop/missing'], $checks['broken_links']['params']['urls']);

        // Unsupported claims, invented numbers and unknown features never reach the customer.
        $this->assertSame(['ai', 'ai', 'ai'], array_column($analysis->result('recommendations')['items'], 'source'));
        $this->assertEqualsCanonicalizing(['scheduler', 'seo', 'crm'], array_column($analysis->result('recommendations')['items'], 'feature'));
        $this->assertSame(1, $this->aiCalls());
        $usage = $analysis->usage->sole();
        $this->assertSame([2000, 600], [$usage->input_tokens, $usage->output_tokens]);
        $this->assertEqualsWithDelta(2000 * 0.30 / 1e6 + 600 * 2.5 / 1e6, $usage->cost_usd, 0.000001);

        $this->assertSame(90, $analysis->score['coverage']);
        $this->assertNotNull($analysis->score['value']);
    }

    public function test_crawling_stays_within_its_limits_and_respects_robots(): void
    {
        $this->fakeSite();
        $this->analyse();
        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->method().' '.$pair[0]->url());
        $this->assertSame([], $sent->filter(fn ($u) => str_contains($u, '/private'))->all());
        // Homepage, 3 pages, robots, sitemap, at most 8 link checks and one confirmation.
        $this->assertLessThanOrEqual(15, $sent->count());
        $this->assertSame($sent->count(), $sent->unique()->count(), 'no address is fetched twice');
    }

    public function test_the_ai_sees_facts_only_and_the_key_stays_out_of_the_address(): void
    {
        $this->aiKey();
        $this->fakeSite();
        $this->analyse();
        [$request] = Http::recorded(fn ($r) => str_contains($r->url(), 'generativelanguage'))->first();
        $prompt = $request->data()['contents'][0]['parts'][0]['text'];
        $this->assertStringNotContainsString('test-key', $request->url());
        $this->assertStringNotContainsString('<h1', $prompt);
        $this->assertStringNotContainsString('555', $prompt);
        $this->assertLessThan(12000, mb_strlen($prompt));
        $this->assertSame(config('growth.ai.max_output_tokens'), $request->data()['generationConfig']['maxOutputTokens']);
    }

    public function test_public_data_and_ai_answers_are_reused_for_the_same_address(): void
    {
        $this->aiKey();
        $this->fakeSite();
        $this->analyse();
        $before = Http::recorded()->count();
        $second = $this->analyse('https://www.acme.shop/', $this->seller());
        $this->assertSame('completed', $second->status);
        $this->assertSame($before, Http::recorded()->count());
        $this->assertTrue($second->modules->firstWhere('module', 'discovery')->cache_hit);
        $this->assertCount(0, $second->usage);
    }

    public function test_an_ai_timeout_is_retried_once_booked_and_replaced_by_rules(): void
    {
        $this->aiKey();
        $this->fakeSite(fn () => throw new ConnectionException('timed out'));
        $analysis = $this->analyse();
        $this->assertSame(['partial', 'timeout'], [$analysis->status, $analysis->modules->firstWhere('module', 'recommendations')->reason]);
        $this->assertSame([true, true], $analysis->usage->pluck('cost_estimated')->all());
        $items = $analysis->result('recommendations')['items'];
        $this->assertGreaterThanOrEqual(3, count($items));
        $this->assertSame(['rules'], array_values(array_unique(array_column($items, 'source'))));
    }

    public function test_an_invalid_ai_answer_is_never_shown(): void
    {
        $this->aiKey();
        $this->fakeSite(Http::response(['candidates' => [['content' => ['parts' => [['text' => 'not json']]]]], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5]]));
        $analysis = $this->analyse();
        $this->assertSame('invalid', $analysis->modules->firstWhere('module', 'recommendations')->reason);
        $this->assertSame(2, $this->aiCalls());
        $this->assertArrayNotHasKey('summary', $analysis->result('recommendations'));
    }

    public function test_budgets_stop_ai_requests_but_not_the_report(): void
    {
        $this->aiKey();
        config(['growth.ai.budget_usd' => 0.001]);
        $this->fakeSite();
        $analysis = $this->analyse();
        $this->assertSame('budget', $analysis->modules->firstWhere('module', 'recommendations')->reason);

        config(['growth.ai.budget_usd' => 0.05]);
        GrowthUsage::create(['module' => 'recommendations', 'kind' => 'ai', 'provider' => 'gemini', 'cost_usd' => 5]);
        $second = $this->analyse('acme.shop', $this->seller());
        $this->assertSame('daily_budget', $second->modules->firstWhere('module', 'recommendations')->reason);
        $this->assertSame(0, $this->aiCalls());
        $this->assertTrue($second->hasReport());
        $this->assertGreaterThanOrEqual(3, count($second->result('recommendations')['items']));
    }

    public function test_an_unavailable_website_fails_clearly_and_can_be_corrected(): void
    {
        $this->aiKey();
        $this->fakeSite(null, ['down.shop/*' => fn () => throw new ConnectionException('refused')]);
        $failed = $this->analyse('down.shop');
        $this->assertSame(['failed', 'unreachable'], [$failed->status, $failed->error]);
        $this->assertSame(0, $this->aiCalls());
        $state = app(GrowthPresenter::class)->state($this->user);
        $this->assertSame(['failed', true], [$state['phase'], $state['canStart']]);
        $this->assertNotEmpty($state['error']);

        $this->assertTrue($this->analyse('acme.shop')->hasReport());
        $this->assertFalse(app(GrowthAnalyzer::class)->canStart($this->user));
    }

    public function test_a_social_profile_gets_an_honest_limited_report_without_any_request(): void
    {
        $this->aiKey();
        Http::fake();
        $analysis = $this->analyse('https://instagram.com/acme');
        Http::assertNothingSent();
        $this->assertSame(['partial', 'instagram'], [$analysis->status, $analysis->platform]);
        $this->assertNull($analysis->score['value']);
        $this->assertSame('skipped', $this->statuses($analysis)['seo']);
        $this->assertGreaterThanOrEqual(3, count($analysis->result('recommendations')['items']));
        // The website may follow.
        $this->assertTrue(app(GrowthAnalyzer::class)->canStart($this->user));
    }

    public function test_a_site_without_profiles_is_unknown_not_zero(): void
    {
        Http::fake(['plain.shop/' => $this->page('<h1>Hi</h1><p>'.str_repeat('We repair bicycles quickly and well. ', 20).'</p>', '<title>Plain</title>'), '*' => Http::response('', 404)]);
        $analysis = $this->analyse('plain.shop');
        $this->assertSame([], $analysis->result('social')['profiles']);
        $social = array_column($analysis->score['categories'], null, 'key')['social'];
        $this->assertNull($social['score']);
    }

    public function test_a_store_without_visible_products_shows_its_main_categories(): void
    {
        Http::fake(['store.shop/' => $this->page('<a href="/ar">Home</a><a href="/ar/makeup">Makeup</a><a href="/ar/makeup/lips">Lips</a><a href="/ar/care">Care</a><a href="/ar/care/hair">Hair</a><a href="/ar/privacy">Privacy</a><a href="/ar/orders">Orders</a>'
            .'<a href="https://www.facebook.com/pg/store/about">F</a><p>'.str_repeat('Beauty products delivered to your door. ', 20).'</p>'), '*' => Http::response('', 404)]);
        $analysis = $this->analyse('store.shop');
        $this->assertSame(['Makeup', 'Care'], array_column($analysis->result('products')['items'], 'name'));
        $this->assertSame('store', $analysis->result('social')['profiles'][0]['handle']);
    }

    public function test_a_module_whose_worker_keeps_dying_ends_in_a_clear_failure(): void
    {
        config(['queue.default' => 'sync']);
        Http::fake();
        $analyzer = app(GrowthAnalyzer::class);
        $analysis = $analyzer->start($this->user, 'acme.shop', 'en');
        $analysis->modules->firstWhere('module', 'discovery')->update(['status' => 'processing', 'attempts' => 2, 'started_at' => now()->subMinutes(2)]);
        $analyzer->step($analysis->id);
        $this->assertSame(['failed', 'error'], [($analysis = $this->finish($analysis))->status, $analysis->error]);
        Http::assertNothingSent();
        $this->assertTrue($analyzer->canStart($this->user));
    }

    public function test_one_failed_module_leaves_the_rest_of_the_report(): void
    {
        $this->fakeSite();
        $this->mock(\App\Services\Growth\SeoAudit::class)->shouldReceive('audit')->twice()->andThrow(new \RuntimeException('bug'));
        $analysis = $this->analyse();
        $this->assertSame('partial', $analysis->status);
        $this->assertSame('failed', $this->statuses($analysis)['seo']);
        $this->assertSame('completed', $this->statuses($analysis)['products']);
        $this->assertNull(array_column($analysis->score['categories'], null, 'key')['seo']['score']);
    }

    public function test_pagespeed_failure_or_success_never_holds_up_the_report(): void
    {
        config(['services.google_pagespeed.key' => 'k']);
        $this->fakeSite(null, ['www.googleapis.com/pagespeedonline/*' => Http::sequence()
            ->push(['error' => ['message' => 'quota']], 429)
            ->push(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.4]]]])]);
        $analyzer = app(GrowthAnalyzer::class);
        $first = $this->analyse();
        $this->assertTrue($first->hasReport());
        $analyzer->step($first->id, 'pagespeed');
        $this->assertSame('failed', $this->statuses($first->fresh('modules'))['pagespeed']);
        $this->assertTrue($first->fresh()->hasReport());

        $second = $this->analyse('acme.shop', $this->seller());
        $before = $second->score['value'];
        $analyzer->step($second->id, 'pagespeed');
        $second = $second->fresh(['modules', 'usage']);
        $this->assertSame(40, $second->result('pagespeed')['score']);
        $this->assertLessThan($before, $second->score['value']);
        $this->assertSame('external', $second->usage->firstWhere('module', 'pagespeed')->kind);
    }

    public function test_steps_are_claimed_once_and_a_dead_worker_is_replaced(): void
    {
        $this->fakeSite();
        config(['queue.default' => 'sync']);
        $analyzer = app(GrowthAnalyzer::class);
        $analysis = $analyzer->start($this->user, 'acme.shop', 'en');
        $analysis->modules->firstWhere('module', 'discovery')->update(['status' => 'processing', 'attempts' => 1, 'started_at' => now()]);
        $this->assertFalse($analyzer->step($analysis->id));
        Http::assertNothingSent();

        $this->travel(2)->minutes();
        $this->assertTrue($this->finish($analysis)->hasReport());
    }

    public function test_the_queue_gets_short_jobs_and_a_second_start_joins_the_first(): void
    {
        Queue::fake();
        config(['queue.default' => 'database']);
        $analyzer = app(GrowthAnalyzer::class);
        $first = $analyzer->start($this->user, 'acme.shop', 'en');
        $second = $analyzer->start($this->user, 'other.shop', 'en');
        $this->assertSame($first->id, $second->id);
        Queue::assertPushed(RunGrowthStep::class, 2);
        $this->fakeSite();
        (new RunGrowthStep($first->id))->handle($analyzer);
        Queue::assertPushed(RunGrowthStep::class, 3);
    }

    public function test_score_rules(): void
    {
        $score = new GrowthScore;
        $site = ['https' => true, 'ms' => 500, 'thin' => false, 'pages' => [['viewport' => true]]];
        $result = $score->calculate($site, ['score' => 100], ['profiles' => []], ['name' => 'A', 'description' => 'B'], null);
        // website 100×25 + seo 100×30 + information 40×20 over 75 covered points.
        $this->assertSame([84, 75, 'medium'], [$result['value'], $result['coverage'], $result['confidence']]);
        $this->assertNull($score->calculate($site, null, null, null, null)['value']);
    }

    public function test_arabic_has_the_same_texts(): void
    {
        $this->assertSame(array_keys(Arr::dot(require lang_path('en/growth.php'))), array_keys(Arr::dot(require lang_path('ar/growth.php'))));
        $this->assertStringNotContainsString('Socialeaz', json_encode(require lang_path('ar/growth.php')));
    }
}

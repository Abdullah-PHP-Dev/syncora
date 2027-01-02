<?php

namespace App\Services\Growth;

use App\Jobs\Growth\RunGrowthStep;
use App\Models\Growth\GrowthAnalysis;
use App\Models\Growth\GrowthModule;
use App\Models\Growth\GrowthUsage;
use App\Models\User;
use App\Services\GoogleSuite\PageSpeedService;
use App\Support\Google\GoogleApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs an analysis as a chain of short steps (one module each). Every step is claimed atomically and
 * its result stored at once, so steps never run twice, a restarted worker continues where it stopped,
 * and one failed module leaves the others intact. PageSpeed runs beside the chain: nothing waits for it.
 */
class GrowthAnalyzer
{
    /** In this order; also the stages of the progress screen. */
    public const CORE = ['discovery', 'website', 'seo', 'social', 'products', 'recommendations', 'report'];

    public function __construct(
        private UrlInspector $urls, private SiteCrawler $crawler, private BusinessFacts $facts, private SeoAudit $seo,
        private GrowthScore $score, private GrowthAi $ai, private Recommendations $recommendations, private PageSpeedService $pageSpeed,
    ) {}

    public function latest(User $user): ?GrowthAnalysis
    {
        return GrowthAnalysis::with('modules')->where('user_id', $user->id)->latest('id')->first();
    }

    /** The newest finished report: a later failed try never hides it. */
    public function report(User $user): ?GrowthAnalysis
    {
        return GrowthAnalysis::with('modules')->where('user_id', $user->id)->whereIn('status', ['completed', 'partial'])->latest('id')->first();
    }

    /** Called at registration: keeps the address. Nothing is fetched before the email is confirmed and the report opened. */
    public function remember(User $user, mixed $input): void
    {
        $input = is_string($input) ? trim($input) : '';
        if ($input === '' || ! config('growth.enabled')) {
            return;
        }
        $this->create($user, $input, app()->getLocale());
    }

    /** May this account start (another) free analysis? */
    public function canStart(User $user): bool
    {
        if (! config('growth.enabled') || $user->workspace_owner_id || ! $user->created_at || Carbon::parse($user->created_at)->lt(now()->subDays(config('growth.eligible_days')))) {
            return false;
        }
        $runs = GrowthAnalysis::where('user_id', $user->id)->whereNotNull('started_at')->get(['source', 'status']);

        // A profile-only report may be followed by one for the website.
        return $runs->count() < config('growth.max_runs') && ! $runs->contains('status', 'processing')
            && ! $runs->contains(fn ($run) => $run->source === 'website' && $run->hasReport());
    }

    /** The address given at registration, still waiting to be analysed. */
    public function waiting(User $user): ?GrowthAnalysis
    {
        $latest = $this->latest($user);

        return $latest?->status === 'pending' && $this->canStart($user) ? $latest : null;
    }

    /** Starts the waiting analysis, or one for a newly typed address. Returns null when not allowed. */
    public function start(User $user, ?string $input, string $locale): ?GrowthAnalysis
    {
        return Cache::lock('growth:start:'.$user->id, 10)->block(5, function () use ($user, $input, $locale) {
            $latest = $this->latest($user);
            // A double click or a second tab joins the running analysis.
            if ($latest?->status === 'processing') {
                return $latest;
            }
            if (! $this->canStart($user)) {
                return null;
            }
            if ($input !== null && $input !== '') {
                $analysis = $latest?->status === 'pending' ? $this->fill($latest, $input, $locale) : $this->create($user, $input, $locale);
            } else {
                $analysis = $latest?->status === 'pending' ? $latest : null;
            }
            if (! $analysis || $analysis->status !== 'pending') {
                return $analysis;
            }
            DB::transaction(function () use ($analysis, $locale) {
                $analysis->update(['status' => 'processing', 'started_at' => now(), 'locale' => $locale]);
                foreach (self::CORE as $module) {
                    $analysis->modules()->create(['module' => $module]);
                }
                $speed = $this->pageSpeedReason($analysis);
                $analysis->modules()->create(['module' => 'pagespeed', 'status' => $speed ? 'skipped' : 'pending', 'reason' => $speed]);
                // Needs paid research: never started by the free analysis.
                $analysis->modules()->create(['module' => 'competitors', 'status' => 'skipped', 'reason' => 'not_included']);
            });
            $this->dispatch($analysis);

            return $analysis->fresh('modules');
        });
    }

    private function create(User $user, string $input, string $locale): GrowthAnalysis
    {
        return $this->fill(new GrowthAnalysis(['user_id' => $user->id, 'mode' => GrowthAnalysis::FREE_ONBOARDING]), $input, $locale);
    }

    private function fill(GrowthAnalysis $analysis, string $input, string $locale): GrowthAnalysis
    {
        $target = $this->urls->inspect($input);
        $analysis->fill([
            'submitted_url' => mb_substr(mb_scrub($input), 0, 500), 'url' => $target['url'] ?? null, 'url_hash' => $target['hash'] ?? null,
            'source' => $target['source'] ?? null, 'platform' => $target['platform'] ?? null, 'locale' => $locale,
            'status' => $target ? 'pending' : 'failed', 'error' => $target ? null : 'invalid_url',
        ])->save();

        return $analysis;
    }

    private function pageSpeedReason(GrowthAnalysis $analysis): ?string
    {
        return match (true) {
            $analysis->source !== 'website' => 'social_profile',
            ! config('growth.modules.pagespeed') => 'disabled',
            ! PageSpeedService::apiKey() => 'not_configured',
            default => null,
        };
    }

    private function dispatch(GrowthAnalysis $analysis): void
    {
        // The sync driver would run everything inside this request; the progress page does it instead.
        if (config('queue.default') !== 'sync') {
            rescue(function () use ($analysis) {
                RunGrowthStep::dispatch($analysis->id);
                RunGrowthStep::dispatch($analysis->id, 'pagespeed');
            });
        }
    }

    /** Progress page poll: continues after the response when no worker has moved the analysis for a few seconds. */
    public function keepMoving(GrowthAnalysis $analysis): void
    {
        $flag = 'growth:auto-run:'.$analysis->id;
        $open = $analysis->modules->reject->done();
        if ($open->isEmpty() || ! config('growth.auto_run')) {
            return;
        }
        $idle = $analysis->modules->max('updated_at')->diffInSeconds(now());
        $busy = $open->contains(fn ($m) => $m->status === 'processing' && $m->started_at?->gt(now()->subSeconds(config('growth.stale_after'))));
        if ($busy || $idle < config('growth.auto_run_after') || ! Cache::add($flag, 1, 10)) {
            return;
        }
        defer(function () use ($analysis) {
            ignore_user_abort(true);
            @set_time_limit(150);
            $until = microtime(true) + 20;
            while (rescue(fn () => $this->step($analysis->id), false) && microtime(true) < $until);
            if (microtime(true) < $until) {
                rescue(fn () => $this->step($analysis->id, 'pagespeed'));
            }
        });
    }

    /** Runs the next core module (or PageSpeed). True when the chain has more to do. */
    public function step(int $id, ?string $only = null): bool
    {
        $analysis = GrowthAnalysis::with('modules')->find($id);
        if (! $analysis || ! $analysis->started_at) {
            return false;
        }
        $order = array_flip(self::CORE);
        $module = $only
            ? $analysis->modules->firstWhere('module', $only)
            : $analysis->modules->filter(fn ($m) => isset($order[$m->module]) && ! $m->done())->sortBy(fn ($m) => $order[$m->module])->first();
        if (! $module || $module->done() || ! $this->claim($module)) {
            return false;
        }
        $started = microtime(true);
        try {
            $outcome = $this->{'run'.ucfirst($module->module)}($analysis) + ['status' => 'completed', 'reason' => null, 'result' => null, 'cached' => false];
        } catch (\Throwable $e) {
            // No message: it can contain the submitted address or a provider's answer.
            Log::warning('Growth analysis step failed.', ['analysis' => $id, 'module' => $module->module, 'error' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $outcome = ['status' => 'failed', 'reason' => 'error', 'result' => null, 'cached' => false, 'retry' => true];
        }
        $again = ! empty($outcome['retry']) && $module->attempts < config('growth.max_attempts');
        $module->update([
            'status' => $again ? 'pending' : $outcome['status'], 'reason' => $outcome['reason'], 'result' => $outcome['result'], 'cache_hit' => $outcome['cached'],
            'finished_at' => $again ? null : now(), 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
        if (! $again) {
            $this->afterwards($analysis->fresh('modules'), $module);
        }

        return $only ? $again : ($again || $module->module !== 'report');
    }

    /** Takes a waiting module, or one whose worker died. Only one process can win. */
    private function claim(GrowthModule $module): bool
    {
        if ($module->status === 'processing' && $module->started_at?->gt(now()->subSeconds(config('growth.stale_after')))) {
            return false;
        }
        if ($module->status === 'processing' && $module->attempts >= config('growth.max_attempts')) {
            // Its worker died repeatedly: give up on this module and let the next step continue.
            $gaveUp = GrowthModule::whereKey($module->id)->where('status', 'processing')->where('attempts', $module->attempts)->update(['status' => 'failed', 'reason' => 'error', 'finished_at' => now(), 'updated_at' => now()]);
            if ($gaveUp && $module->module === 'report') {
                GrowthAnalysis::whereKey($module->growth_analysis_id)->update(['status' => 'partial', 'finished_at' => now()]);
            }
            if ($gaveUp) {
                $this->afterwards(GrowthAnalysis::with('modules')->find($module->growth_analysis_id), $module->refresh());
            }

            return false;
        }
        $won = GrowthModule::whereKey($module->id)->where('status', $module->status)->where('attempts', $module->attempts)
            ->update(['status' => 'processing', 'attempts' => $module->attempts + 1, 'started_at' => now(), 'updated_at' => now()]);
        $module->refresh();

        return $won === 1;
    }

    private function afterwards(GrowthAnalysis $analysis, GrowthModule $module): void
    {
        if ($module->module === 'discovery' && $module->status === 'failed') {
            $analysis->modules()->whereIn('module', ['website', 'seo', 'social', 'products', 'recommendations', 'pagespeed'])->where('status', 'pending')
                ->update(['status' => 'skipped', 'reason' => 'no_site', 'finished_at' => now()]);
        }
        // Whichever of the report and PageSpeed ends last sees the other's result.
        if (in_array($module->module, ['report', 'pagespeed'], true) && $analysis->modules->firstWhere('module', 'report')?->done() && $analysis->status !== 'failed') {
            $analysis->update(['score' => $this->scoreOf($analysis)]);
        }
    }

    private function scoreOf(GrowthAnalysis $analysis): array
    {
        $site = $analysis->result('website') ?: null;

        return $this->score->calculate($site, $analysis->result('seo') ?: null, $analysis->source === 'website' ? $analysis->result('social') : null,
            $analysis->result('discovery')['business'] ?? null, $analysis->result('pagespeed')['score'] ?? null);
    }

    // ---- modules ----

    private function runDiscovery(GrowthAnalysis $analysis): array
    {
        if ($analysis->source === 'social') {
            // Platforms don't allow reading profiles without authorization: only what the address itself says.
            $profile = $this->urls->profile($analysis->url);

            return ['status' => 'partial', 'reason' => 'social_profile', 'result' => ['business' => ['name' => $profile['handle'] ?? $analysis->url]]];
        }
        ['site' => $site, 'error' => $error, 'cached' => $cached] = $this->crawler->site($analysis->url, $analysis->url_hash, 'home');
        if (! $site) {
            return ['status' => 'failed', 'reason' => $error, 'retry' => in_array($error, ['unreachable', 'dns'], true)];
        }

        return ['status' => $site['thin'] ? 'partial' : 'completed', 'reason' => $site['thin'] ? 'thin' : null, 'cached' => $cached, 'result' => ['business' => $this->facts->business($site)]];
    }

    private function runWebsite(GrowthAnalysis $analysis): array
    {
        if ($analysis->source === 'social') {
            return ['status' => 'skipped', 'reason' => 'social_profile'];
        }
        ['site' => $site, 'cached' => $cached] = $this->crawler->site($analysis->url, $analysis->url_hash, 'pages');
        // The other pages usually add contact details and services.
        $analysis->modules->firstWhere('module', 'discovery')?->update(['result' => ['business' => $this->facts->business($site)]]);

        return ['cached' => $cached, 'result' => [
            'url' => $site['url'], 'host' => $site['host'], 'https' => $site['https'], 'ms' => $site['ms'], 'thin' => $site['thin'], 'read_at' => $site['read_at'],
            'pages' => array_map(fn ($p) => ['url' => $p['url'], 'kind' => $p['kind'], 'title' => mb_substr($p['title'], 0, 140), 'viewport' => $p['viewport']], $site['pages']),
        ]];
    }

    private function runSeo(GrowthAnalysis $analysis): array
    {
        if ($analysis->source === 'social') {
            return ['status' => 'skipped', 'reason' => 'social_profile'];
        }
        ['site' => $site, 'cached' => $cached] = $this->crawler->site($analysis->url, $analysis->url_hash);

        return ['cached' => $cached, 'result' => $this->seo->audit($site)];
    }

    private function runSocial(GrowthAnalysis $analysis): array
    {
        if ($analysis->source === 'social') {
            return ['result' => ['profiles' => array_filter([$this->urls->profile($analysis->url)])]];
        }

        return ['result' => ['profiles' => $this->facts->social($this->crawler->site($analysis->url, $analysis->url_hash)['site'])]];
    }

    private function runProducts(GrowthAnalysis $analysis): array
    {
        if ($analysis->source === 'social') {
            return ['status' => 'skipped', 'reason' => 'social_profile'];
        }

        return ['result' => ['items' => $this->facts->products($this->crawler->site($analysis->url, $analysis->url_hash)['site'])]];
    }

    private function runRecommendations(GrowthAnalysis $analysis): array
    {
        $ai = ['result' => null, 'reason' => 'social_profile', 'cached' => false];
        // A profile address alone gives the AI nothing to reason about: no paid call.
        if ($analysis->source === 'website') {
            $ai = $this->ai->analyse($analysis, $this->crawler->site($analysis->url, $analysis->url_hash)['site']);
        }
        $result = $ai['result'] ?? [];

        return [
            'status' => $ai['result'] || $ai['reason'] === 'social_profile' ? 'completed' : 'partial', 'reason' => $ai['reason'], 'cached' => $ai['cached'],
            'result' => array_diff_key($result, ['recommendations' => 1]) + ['items' => $this->recommendations->complete($result['recommendations'] ?? [], $analysis)],
        ];
    }

    private function runReport(GrowthAnalysis $analysis): array
    {
        $modules = $analysis->modules->whereIn('module', self::CORE);
        $discovery = $modules->firstWhere('module', 'discovery');
        $failed = $discovery->status === 'failed';
        $partial = $modules->whereIn('status', ['failed', 'partial'])->isNotEmpty();
        $analysis->update(['status' => $failed ? 'failed' : ($partial ? 'partial' : 'completed'), 'error' => $failed ? $discovery->reason : null, 'finished_at' => now()]);

        return $failed ? ['status' => 'skipped', 'reason' => 'no_site'] : [];
    }

    private function runPagespeed(GrowthAnalysis $analysis): array
    {
        $key = 'growth:pagespeed:'.$analysis->url_hash;
        if ($cached = Cache::get($key)) {
            return ['cached' => true, 'result' => $cached];
        }
        $day = 'growth:pagespeed-day:'.now()->toDateString();
        Cache::add($day, 0, now()->addDays(2));
        if (Cache::increment($day) > config('growth.pagespeed.daily_limit')) {
            return ['status' => 'skipped', 'reason' => 'quota'];
        }
        // Google loads the page itself; give it only an address that passed our own checks.
        $site = $this->crawler->site($analysis->url, $analysis->url_hash, 'home')['site'];
        if (! $site) {
            return ['status' => 'skipped', 'reason' => 'no_site'];
        }
        $started = microtime(true);
        $error = null;
        try {
            $data = $this->pageSpeed->analyse($site['url'], 'mobile', $analysis->locale, null, config('growth.pagespeed.timeout'));
        } catch (GoogleApiException $e) {
            $error = $e->toArray()['code'] ?? 'error';
        }
        GrowthUsage::create(['growth_analysis_id' => $analysis->id, 'module' => 'pagespeed', 'kind' => 'external', 'provider' => 'google_pagespeed', 'success' => ! $error,
            'error' => $error ? mb_substr($error, 0, 40) : null, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);
        if ($error || $data['score'] === null) {
            return ['status' => 'failed', 'reason' => 'provider'];
        }
        $result = ['score' => $data['score'], 'lcp' => $data['lab']['lcp']['display'] ?? null, 'cls' => $data['lab']['cls']['display'] ?? null, 'tbt' => $data['lab']['tbt']['display'] ?? null];
        Cache::put($key, $result, now()->addHours(config('growth.cache_hours.pagespeed')));

        return ['result' => $result];
    }
}

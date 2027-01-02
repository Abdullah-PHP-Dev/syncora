<?php

namespace App\Services\Growth;

use App\Models\Growth\GrowthAnalysis;
use App\Models\User;
use App\Services\PackageAccessService;

/** What the page may know about an account's analysis. Costs, tokens, models and internal errors stay on the server. */
class GrowthPresenter
{
    public function __construct(private GrowthAnalyzer $analyzer, private PackageAccessService $access) {}

    public function state(User $user): array
    {
        $latest = $this->analyzer->latest($user);
        $canStart = $this->analyzer->canStart($user);
        $shown = in_array($latest?->status, ['processing', null], true) || $latest->hasReport() ? $latest : ($this->analyzer->report($user) ?? $latest);
        $phase = match (true) {
            ! $shown => 'new',
            $shown->hasReport() => 'report',
            $shown->status === 'processing' => 'running',
            $shown->status === 'pending' => $canStart ? 'ready' : 'new',
            default => 'failed',
        };

        return [
            'phase' => $phase,
            'canStart' => $canStart,
            'submitted' => $shown?->submitted_url,
            'error' => $phase === 'failed' ? __('growth.errors.'.($shown->error ?: 'error')) : null,
            'stages' => $shown && $shown->started_at ? $this->stages($shown) : [],
            // PageSpeed may still be on its way after the report is ready.
            'pending' => $phase === 'running' || ($phase === 'report' && $shown->modules->contains(fn ($m) => ! $m->done())),
            'data' => $shown && $shown->started_at && $phase !== 'failed' ? $this->data($shown, $user) : null,
        ];
    }

    private function stages(GrowthAnalysis $analysis): array
    {
        return array_map(function (string $key) use ($analysis) {
            $module = $analysis->modules->firstWhere('module', $key);

            return ['key' => $key, 'status' => $module?->status ?? 'pending', 'reason' => $module?->reason && trans()->has('growth.reasons.'.$module->reason) ? __('growth.reasons.'.$module->reason) : null];
        }, GrowthAnalyzer::CORE);
    }

    private function data(GrowthAnalysis $analysis, User $user): array
    {
        $status = fn (string $module) => $analysis->modules->firstWhere('module', $module)?->status ?? 'pending';
        $business = $analysis->result('discovery')['business'] ?? null;
        $ai = $analysis->result('recommendations');
        $website = $analysis->result('website');
        $seo = $analysis->result('seo');
        $items = array_map(fn ($item) => $this->recommendation($item, $user), $ai['items'] ?? []);

        return [
            'source' => $analysis->source,
            'dir' => $analysis->locale === 'ar' ? 'rtl' : 'ltr', // of the stored report texts
            'platform' => $analysis->platform,
            'url' => $website['url'] ?? $analysis->url,
            'host' => $website['host'] ?? parse_url((string) $analysis->url, PHP_URL_HOST),
            'analysed_at' => $analysis->finished_at?->locale(app()->getLocale())->translatedFormat('j F Y'),
            'thin' => (bool) ($website['thin'] ?? false),
            'business' => $business,
            'ai' => array_intersect_key($ai, array_flip(['summary', 'industry', 'audience', 'market', 'positioning'])),
            'ai_used' => ! empty($ai['summary']) || collect($items)->contains('source', 'ai'),
            'score' => $analysis->score,
            'website' => $website ? ['https' => $website['https'], 'seconds' => round($website['ms'] / 1000, 1), 'pages' => array_map(fn ($p) => ['url' => $p['url'], 'title' => $p['title'] ?: $p['url'], 'kind' => $p['kind']], $website['pages'])] : null,
            'pagespeed' => ['status' => $status('pagespeed')] + $analysis->result('pagespeed'),
            'seo' => $seo ? $this->seo($seo) : null,
            'seo_status' => $status('seo'),
            'social' => $status('social') === 'completed' ? ($analysis->result('social')['profiles'] ?? []) : null,
            'products' => $status('products') === 'completed' ? array_map(fn ($i) => $i['source'] === 'category' ? ['category' => __('growth.ui.products.category')] + $i : $i, $analysis->result('products')['items'] ?? []) : null,
            'products_status' => $status('products'),
            'recommendations' => $items,
            'roadmap' => $ai ? $this->roadmap($analysis, $items, $seo) : null,
        ];
    }

    private function seo(array $seo): array
    {
        $order = ['fail' => 0, 'warning' => 1, 'unknown' => 2, 'pass' => 3];
        $severity = ['critical' => 0, 'warning' => 1, 'opportunity' => 2];
        $checks = array_map(function (array $check) {
            $base = 'growth.checks.'.$check['key'].'.';

            return ['key' => $check['key'], 'status' => $check['status'], 'severity' => $check['severity'], 'label' => __($base.'label'),
                'text' => $check['status'] === 'unknown' ? __('growth.ui.seo.unknown') : __($base.$check['message'], array_filter($check['params'], 'is_scalar')),
                'why' => __($base.'why'), 'fix' => __($base.'fix'), 'urls' => $check['params']['urls'] ?? []];
        }, $seo['checks']);
        usort($checks, fn ($a, $b) => [$order[$a['status']], $severity[$a['severity']]] <=> [$order[$b['status']], $severity[$b['severity']]]);

        return ['score' => $seo['score'], 'pages' => $seo['pages'], 'checks' => $checks];
    }

    private function recommendation(array $item, User $user): array
    {
        $route = Recommendations::features()[$item['feature']] ?? null;
        $modules = $route ? $this->access->modulesForRoute($route) : [];

        return array_diff_key($item, ['evidence' => 1]) + [
            'feature_name' => __('growth.features.'.$item['feature'].'.name'),
            'cta' => $route ? __('growth.features.'.$item['feature'].'.cta') : null,
            'url' => $route ? route($route) : null,
            'included' => collect($modules)->every(fn ($module) => rescue(fn () => $this->access->allows($user, $module), true, false)),
        ];
    }

    /** Built from the findings themselves; no extra AI text. */
    private function roadmap(GrowthAnalysis $analysis, array $items, array $seo): array
    {
        $fixes = collect($seo ? $this->seo($seo)['checks'] : [])->whereIn('status', ['fail', 'warning']);
        // The concrete fixes already say what the SEO recommendation does.
        $titles = collect($items)->reject(fn ($item) => $item['feature'] === 'seo' && $fixes->isNotEmpty());

        return [
            'now' => $fixes->where('severity', 'critical')->pluck('fix')->take(2)->concat($titles->where('priority', 'high')->pluck('title'))->take(4)->values()->all(),
            'soon' => $fixes->where('severity', '!=', 'critical')->pluck('fix')->take(2)->concat($titles->where('priority', '!=', 'high')->pluck('title'))->take(4)->values()->all(),
            'next' => array_values(array_filter([
                __('growth.ui.roadmap.connect'),
                $analysis->source === 'social' ? __('growth.ui.roadmap.website') : null,
                __('growth.ui.roadmap.publish'), __('growth.ui.roadmap.measure'),
            ])),
        ];
    }
}

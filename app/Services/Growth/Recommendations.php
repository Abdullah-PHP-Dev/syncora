<?php

namespace App\Services\Growth;

use App\Models\Growth\GrowthAnalysis;
use App\Services\PlatformEngagement\AiRecommendations;
use Illuminate\Support\Facades\Route;

/** Three to five recommendations: the AI's, each checked against the facts, filled up with rule-based ones. */
class Recommendations
{
    private const PRIORITY = ['high' => 0, 'medium' => 1, 'low' => 2];

    public function __construct(private BusinessFacts $facts) {}

    /** feature keys whose screen exists. @return array<string, string> */
    public static function features(): array
    {
        return array_filter(config('growth.features'), fn ($route) => Route::has($route));
    }

    /** Keeps only recommendations that cite real facts, use a real feature and state no number we did not supply. */
    public function checked(array $candidates, array $facts, string $source): array
    {
        $numbers = array_fill_keys(AiRecommendations::numbers($source), true);
        $kept = [];
        foreach ($candidates as $item) {
            if (! is_array($item) || ! isset(self::features()[$item['feature'] ?? '']) || isset($kept[$item['feature']])) {
                continue;
            }
            $evidence = array_values(array_intersect(array_filter((array) ($item['evidence'] ?? []), 'is_string'), array_keys($facts)));
            $texts = [];
            foreach (['title' => 110, 'discovered' => 400, 'why' => 400, 'action' => 400, 'how' => 400] as $field => $max) {
                $texts[$field] = self::text($item[$field] ?? '', $max);
            }
            // An internal key in the text ("multi_platform") is not something a customer should read.
            if (preg_match('/\b[a-z]+[_.][a-z_]+\b/', implode(' ', array_map('strval', $texts)))) {
                continue;
            }
            if (! $evidence || in_array(null, $texts, true) || array_filter(AiRecommendations::numbers(implode(' ', $texts)), fn ($n) => ! isset($numbers[$n]))) {
                continue;
            }
            $kept[$item['feature']] = $texts + ['feature' => $item['feature'], 'priority' => isset(self::PRIORITY[$item['priority'] ?? '']) ? $item['priority'] : 'medium', 'evidence' => $evidence, 'source' => 'ai'];
        }

        return array_slice(array_values($kept), 0, 5);
    }

    /** Plain text within the limit, without links or markup - else null. */
    public static function text(mixed $text, int $max): ?string
    {
        $text = is_string($text) ? trim(preg_replace('/\s+/u', ' ', $text) ?? '') : '';

        return $text === '' || mb_strlen($text) > $max || preg_match('~https?://|www\.|[<>]|\{\{|\]\(~i', $text) ? null : $text;
    }

    /** Fills up to three (never repeating a feature) and puts the most important first. */
    public function complete(array $items, GrowthAnalysis $analysis): array
    {
        $used = array_column($items, 'feature');
        foreach ($this->rules($analysis) as $rule) {
            if (count($items) >= 3) {
                break;
            }
            if (! in_array($rule['feature'], $used, true)) {
                $items[] = $rule;
                $used[] = $rule['feature'];
            }
        }
        usort($items, fn ($a, $b) => self::PRIORITY[$a['priority']] <=> self::PRIORITY[$b['priority']]);

        return $items;
    }

    /** @return array<int, array> in order of preference */
    public function rules(GrowthAnalysis $analysis): array
    {
        $facts = $this->facts->facts($analysis);
        $locale = $analysis->locale;
        $name = $analysis->result('discovery')['business']['name'] ?? $analysis->url;
        $platforms = collect($analysis->result('social')['profiles'] ?? [])->pluck('platform')->unique()->map(fn ($p) => trans('growth.platforms.'.$p, [], $locale))->join(trans('growth.separator', [], $locale));
        $items = implode(trans('growth.separator', [], $locale), array_slice(array_column($analysis->result('products')['items'] ?? [], 'name'), 0, 3));
        $seo = array_values(array_filter($analysis->result('seo')['checks'] ?? [], fn ($c) => $c['status'] === 'fail' || ($c['status'] === 'warning' && $c['severity'] !== 'opportunity')));
        usort($seo, fn ($a, $b) => SeoAudit::CHECKS[$b['key']][0] <=> SeoAudit::CHECKS[$a['key']][0]);
        $issues = implode(trans('growth.separator', [], $locale), array_map(fn ($c) => trans('growth.checks.'.$c['key'].'.label', [], $locale), array_slice($seo, 0, 3)));
        $critical = (bool) array_filter($seo, fn ($c) => $c['severity'] === 'critical' && $c['status'] === 'fail');

        $rules = [
            ['seo', 'seo', $critical ? 'high' : 'medium', $seo !== [], array_map(fn ($c) => 'seo.'.$c['key'], array_slice($seo, 0, 3))],
            ['publish', 'scheduler', 'high', $platforms !== '', ['social.profiles']],
            ['presence', 'multi_platform', 'high', isset($facts['social.none']), ['social.none']],
            ['showcase', 'ai_content', 'medium', $items !== '', ['offer.items']],
            ['whatsapp', 'inbox', 'medium', isset($facts['contact.whatsapp']), ['contact.whatsapp']],
            ['leads', 'crm', 'medium', isset($facts['contact.direct']), ['contact.direct']],
            ['contact', 'whatsapp', 'high', isset($facts['contact.none']), ['contact.none']],
            ['messages', 'inbox', 'medium', $platforms !== '', ['social.profiles']],
            ['measure', 'analytics', 'low', true, []],
            ['followup', 'crm', 'low', true, []],
            ['content', 'scheduler', 'medium', true, []],
        ];
        $result = [];
        foreach ($rules as [$key, $feature, $priority, $applies, $evidence]) {
            if ($applies && isset(self::features()[$feature])) {
                $text = fn (string $field) => trans('growth.rules.'.$key.'.'.$field, ['name' => $name, 'platforms' => $platforms, 'items' => $items, 'issues' => $issues], $locale);
                $result[] = ['title' => $text('title'), 'discovered' => $text('discovered'), 'why' => $text('why'), 'action' => $text('action'), 'how' => $text('how'),
                    'feature' => $feature, 'priority' => $priority, 'evidence' => $evidence, 'source' => 'rules'];
            }
        }

        return $result;
    }
}

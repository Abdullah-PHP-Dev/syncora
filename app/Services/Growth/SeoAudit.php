<?php

namespace App\Services\Growth;

/**
 * The basic SEO audit: fixed rules on the pages that were read, no AI (docs/growth-intelligence.md).
 * Each check is pass (full weight), warning (half) or fail (none). A check that could not be made is
 * "unknown" and left out of the score.
 */
class SeoAudit
{
    /** check => [weight, severity when it fails] */
    public const CHECKS = [
        'https' => [12, 'critical'], 'indexable' => [12, 'critical'], 'title' => [12, 'critical'], 'description' => [10, 'warning'],
        'h1' => [8, 'warning'], 'headings' => [4, 'opportunity'], 'viewport' => [10, 'critical'], 'canonical' => [5, 'opportunity'],
        'image_alt' => [6, 'warning'], 'sitemap' => [6, 'warning'], 'robots' => [3, 'opportunity'], 'broken_links' => [6, 'warning'],
        'structured_data' => [3, 'opportunity'], 'open_graph' => [3, 'opportunity'],
    ];

    /** @return array{score: int, checks: array, pages: int} */
    public function audit(array $site): array
    {
        $pages = $site['pages'];
        $count = count($pages);
        $home = $pages[0];
        $with = fn (callable $bad) => count(array_filter($pages, $bad));
        // A JavaScript-only page may add its headings and images later.
        $readable = ! $site['thin'] && ! $site['truncated'];
        $checks = [];
        $set = function (string $key, ?string $status, string $message, array $params = []) use (&$checks) {
            $checks[] = ['key' => $key, 'status' => $status ?? 'unknown', 'severity' => self::CHECKS[$key][1], 'message' => $message, 'params' => $params];
        };
        $share = fn (int $bad) => $bad === 0 ? 'pass' : ($bad === $count ? 'fail' : 'warning');

        $set('https', $site['https'] ? 'pass' : 'fail', $site['https'] ? 'ok' : 'missing');
        $set('indexable', $home['noindex'] ? 'fail' : 'pass', $home['noindex'] ? 'noindex' : 'ok');

        $missing = $with(fn ($p) => $p['title'] === '');
        $long = $with(fn ($p) => mb_strlen($p['title']) > 65);
        $set('title', $missing ? $share($missing) : ($long ? 'warning' : 'pass'), $missing ? 'missing' : ($long ? 'long' : 'ok'), ['bad' => $missing ?: $long, 'count' => $count]);

        $missing = $with(fn ($p) => $p['description'] === '');
        $long = $with(fn ($p) => mb_strlen($p['description']) > 170);
        $set('description', $missing ? $share($missing) : ($long ? 'warning' : 'pass'), $missing ? 'missing' : ($long ? 'long' : 'ok'), ['bad' => $missing ?: $long, 'count' => $count]);

        $missing = $with(fn ($p) => $p['h1_count'] === 0);
        $many = $with(fn ($p) => $p['h1_count'] > 1);
        $set('h1', $readable ? ($missing ? $share($missing) : ($many ? 'warning' : 'pass')) : null, ! $readable ? 'unknown' : ($missing ? 'missing' : ($many ? 'multiple' : 'ok')), ['bad' => $missing ?: $many, 'count' => $count]);

        $flat = $with(fn ($p) => ! $p['h2']);
        $set('headings', $readable ? $share($flat) : null, ! $readable ? 'unknown' : ($flat ? 'flat' : 'ok'), ['bad' => $flat, 'count' => $count]);

        $bad = $with(fn ($p) => ! $p['viewport']);
        $set('viewport', $share($bad), $bad ? 'missing' : 'ok', ['bad' => $bad, 'count' => $count]);
        $bad = $with(fn ($p) => ! $p['canonical']);
        $set('canonical', $share($bad), $bad ? 'missing' : 'ok', ['bad' => $bad, 'count' => $count]);

        $images = array_sum(array_column($pages, 'images'));
        $noAlt = array_sum(array_column($pages, 'images_without_alt'));
        $set('image_alt', $images === 0 ? null : ($noAlt === 0 ? 'pass' : ($noAlt / $images > 0.5 ? 'fail' : 'warning')), $images === 0 ? 'unknown' : ($noAlt ? 'missing' : 'ok'), ['bad' => $noAlt, 'count' => $images]);

        foreach (['sitemap', 'robots'] as $key) {
            $set($key, $site[$key] === null ? null : ($site[$key] ? 'pass' : 'fail'), $site[$key] === null ? 'unknown' : ($site[$key] ? 'ok' : 'missing'));
        }
        ['checked' => $checked, 'broken' => $broken] = $site['links'];
        $set('broken_links', $checked === 0 ? null : (! $broken ? 'pass' : (count($broken) > 1 ? 'fail' : 'warning')), $checked === 0 ? 'unknown' : ($broken ? 'broken' : 'ok'), ['bad' => count($broken), 'count' => $checked, 'urls' => array_slice($broken, 0, 5)]);

        $any = $with(fn ($p) => (bool) $p['schema_types']) > 0;
        $set('structured_data', $any ? 'pass' : 'fail', $any ? 'ok' : 'missing');
        $og = count(array_intersect_key($home['og'], ['title' => 1, 'description' => 1, 'image' => 1]));
        $set('open_graph', $og === 3 ? 'pass' : ($og ? 'warning' : 'fail'), $og === 3 ? 'ok' : ($og ? 'partial' : 'missing'));

        return ['score' => self::score($checks), 'checks' => $checks, 'pages' => $count];
    }

    public static function score(array $checks): int
    {
        $total = $earned = 0;
        foreach ($checks as $check) {
            if ($check['status'] !== 'unknown') {
                $weight = self::CHECKS[$check['key']][0];
                $total += $weight;
                $earned += $weight * ['pass' => 1, 'warning' => 0.5, 'fail' => 0][$check['status']];
            }
        }

        return $total ? (int) round($earned / $total * 100) : 0;
    }
}

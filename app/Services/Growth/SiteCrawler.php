<?php

namespace App\Services\Growth;

use Illuminate\Support\Facades\Cache;

/**
 * The bounded crawl: robots.txt, the homepage, up to three relevant internal pages, the sitemap and
 * a few link checks. The result holds public facts only, so it is cached by address and shared
 * between accounts; nothing user-specific goes in.
 */
class SiteCrawler
{
    private const KINDS = [
        'about' => '~about|who-we-are|our-story|company|من-نحن|عن-|من نحن|عن الشركة|قصتنا~iu',
        'services' => '~services?|solutions?|what-we-do|خدمات|حلول~iu',
        'products' => '~products?|shop|store|collections?|catalog|menu|pricing|منتجات|المتجر|تسوق~iu',
        'contact' => '~contact|get-in-touch|branches|locations|اتصل|تواصل~iu',
    ];

    private float $deadline;

    public function __construct(private SafeFetcher $fetcher, private PageReader $reader) {}

    /**
     * The site's facts, read up to a stage: home (the submitted page), pages (internal pages),
     * checks (sitemap, links). Finished stages come from the cache.
     *
     * @return array{site: ?array, error: ?string, cached: bool}
     */
    public function site(string $url, string $hash, string $upTo = 'checks'): array
    {
        $key = 'growth:site:v3:'.$hash;

        // Two accounts (or two workers) on the same address: the second waits and reuses the result.
        return Cache::lock($key.':lock', 80)->block(20, function () use ($key, $url, $upTo) {
            $site = Cache::get($key);
            $cached = true;
            foreach (['home', 'pages', 'checks'] as $stage) {
                if (! in_array($stage, $site['stages'] ?? [], true)) {
                    $cached = false;
                    $this->deadline = microtime(true) + config('growth.crawl.max_seconds');
                    if ($stage === 'home') {
                        [$site, $error] = $this->home($url);
                        if (! $site) {
                            return ['site' => null, 'error' => $error, 'cached' => false];
                        }
                    } else {
                        $site = $this->{$stage}($site);
                    }
                    $site['stages'][] = $stage;
                    Cache::put($key, $site, now()->addHours(config('growth.cache_hours.site')));
                }
                if ($stage === $upTo) {
                    break;
                }
            }

            return ['site' => $site, 'error' => null, 'cached' => $cached];
        });
    }

    private function home(string $url): array
    {
        $policies = [];
        $allow = $this->guard($policies);
        $home = $this->fetcher->get($url, allow: $allow);
        // Typed without "https://" and the site only answers on http.
        if (! $home['ok'] && $home['error'] === 'unreachable' && str_starts_with($url, 'https://')) {
            $home = $this->fetcher->get('http://'.substr($url, 8), allow: $allow);
        }
        if (! $home['ok']) {
            return [null, $home['error'] ?? (in_array($home['status'], [401, 403, 429, 503], true) ? 'refused' : 'http_error')];
        }
        $page = $this->reader->read($home['body'], $home['url'], 'home', $home['type']);
        $page['noindex'] = $page['noindex'] || str_contains($home['robots'], 'noindex');

        return [[
            'url' => $home['url'], 'host' => parse_url($home['url'], PHP_URL_HOST), 'https' => str_starts_with($home['url'], 'https://'),
            'ms' => $home['ms'], 'truncated' => $home['truncated'],
            // Almost no text without JavaScript: absent content can't be told apart from content we can't see.
            'thin' => $page['words'] < 60,
            'robots' => $policies[self::root($home['url'])]['found'] ?? null, 'sitemap' => null, 'links' => ['checked' => 0, 'broken' => []],
            'policies' => $policies, 'pages' => [$page], 'stages' => [], 'read_at' => now()->toIso8601String(),
        ], null];
    }

    private function pages(array $site): array
    {
        $allow = $this->guard($site['policies']);
        $read = [UrlInspector::hash($site['url']) => true];
        foreach ($this->pick($site['pages'][0]['internal'], $read) as $kind => $target) {
            if (! $this->time()) {
                break;
            }
            $answer = $this->fetcher->get($target, allow: $allow);
            // A redirect to a page that was already read adds nothing.
            if ($answer['ok'] && ! isset($read[UrlInspector::hash($answer['url'])])) {
                $site['pages'][] = $this->reader->read($answer['body'], $answer['url'], $kind, $answer['type']);
                $read[UrlInspector::hash($answer['url'])] = true;
            }
            $read[UrlInspector::hash($target)] = true;
        }

        return $site;
    }

    private function checks(array $site): array
    {
        $allow = $this->guard($site['policies']);
        $read = array_fill_keys(array_map(fn ($p) => UrlInspector::hash($p['url']), $site['pages']), true);
        $root = self::root($site['url']);
        $site['sitemap'] = $this->sitemap($site['policies'][$root]['sitemaps'][0] ?? $root.'/sitemap.xml');
        $site['links'] = $this->checkLinks($site['pages'], $read, $allow);

        return $site;
    }

    /** robots.txt of each host, read once. */
    private function guard(array &$policies): callable
    {
        return function (string $target) use (&$policies) {
            $root = self::root($target);
            $policies[$root] ??= $this->robots($root);

            return self::allowed($policies[$root]['rules'], $target);
        };
    }

    private static function root(string $url): string
    {
        return implode('/', array_slice(explode('/', $url), 0, 3));
    }

    /** At most one page per kind, the shortest address first. @return array<string, string> */
    private function pick(array $links, array $skip): array
    {
        $chosen = [];
        foreach (self::KINDS as $kind => $pattern) {
            $matches = array_filter($links, fn ($l) => ! isset($skip[UrlInspector::hash($l['url'])]) && ! in_array($l['url'], $chosen, true)
                && ! preg_match('~\.(pdf|jpe?g|png|webp|zip|docx?)$|/(login|register|cart|account|blog|news)(/|$)~i', (string) parse_url($l['url'], PHP_URL_PATH))
                && preg_match($pattern, rawurldecode((string) parse_url($l['url'], PHP_URL_PATH)).' '.(mb_strlen($l['text']) < 40 ? $l['text'] : '')));
            usort($matches, fn ($a, $b) => strlen($a['url']) <=> strlen($b['url']));
            if ($matches) {
                $chosen[$kind] = $matches[0]['url'];
            }
        }

        return array_slice($chosen, 0, max(0, config('growth.crawl.internal_pages')), true);
    }

    /** Only a repeated 404/410 counts as broken: refusals and timeouts prove nothing. */
    private function checkLinks(array $pages, array $fetched, callable $allow): array
    {
        $checked = 0;
        $broken = [];
        foreach ($pages as $page) {
            foreach ($page['internal'] as $link) {
                $hash = UrlInspector::hash($link['url']);
                if (isset($fetched[$hash]) || preg_match('~/(logout|signout|cart|delete|unsubscribe)|[?&](add|remove|action)~i', $link['url'])) {
                    continue;
                }
                if ($checked >= config('growth.crawl.link_checks') || ! $this->time()) {
                    break 2;
                }
                $fetched[$hash] = true;
                $timeout = config('growth.crawl.link_timeout');
                $answer = $this->fetcher->get($link['url'], 'HEAD', $timeout, $allow);
                if (in_array($answer['status'], [404, 410], true)) {
                    $answer = $this->fetcher->get($link['url'], 'GET', $timeout, $allow);
                    if (in_array($answer['status'], [404, 410], true)) {
                        $broken[] = mb_substr($link['url'], 0, 300);
                    }
                }
                $checked += $answer['status'] > 0 ? 1 : 0;
            }
        }

        return ['checked' => $checked, 'broken' => $broken];
    }

    private function sitemap(string $url): ?bool
    {
        $answer = $this->fetcher->get($url);
        if ($answer['ok']) {
            return (bool) preg_match('/<(urlset|sitemapindex)/i', $answer['body']);
        }

        return in_array($answer['status'], [404, 410], true) ? false : null; // null: could not be checked
    }

    /** @return array{found: ?bool, rules: array, sitemaps: string[]} */
    private function robots(string $root): array
    {
        $answer = $this->fetcher->get($root.'/robots.txt', 'GET', config('growth.crawl.link_timeout'));
        // An HTML page served at /robots.txt is not a robots file.
        $found = $answer['ok'] && ! preg_match('/^\s*</', $answer['body']);

        return ['found' => $found ?: (in_array($answer['status'], [404, 410], true) || $answer['ok'] ? false : null)] + self::parseRobots($found ? $answer['body'] : '');
    }

    public static function parseRobots(string $body): array
    {
        $groups = [];
        $agents = [];
        $inRules = false;
        $sitemaps = [];
        foreach (preg_split('/\R/', $body) as $line) {
            if (! preg_match('/^\s*([a-z-]+)\s*:\s*(.*?)\s*(#.*)?$/i', $line, $m)) {
                continue;
            }
            $field = strtolower($m[1]);
            if ($field === 'user-agent') {
                $agents = $inRules ? [] : $agents;
                $inRules = false;
                $agents[] = strtolower($m[2]);
                $groups[strtolower($m[2])] ??= [];
            } elseif (in_array($field, ['allow', 'disallow'], true)) {
                $inRules = true;
                foreach ($m[2] === '' ? [] : $agents as $agent) {
                    $groups[$agent][] = [$field === 'allow', $m[2]];
                }
            } elseif ($field === 'sitemap') {
                $sitemaps[] = $m[2];
            }
        }

        return ['rules' => $groups['socialeazbot'] ?? $groups['*'] ?? [], 'sitemaps' => array_slice($sitemaps, 0, 3)];
    }

    /** RFC 9309: the longest matching rule wins; Allow wins a tie. */
    public static function allowed(array $rules, string $url): bool
    {
        $path = (parse_url($url, PHP_URL_PATH) ?: '/').(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
        $best = [-1, true];
        foreach (array_slice($rules, 0, 500) as [$allow, $pattern]) {
            $regex = '~^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '~')).'~';
            if (strlen($pattern) < 300 && @preg_match($regex, $path) === 1 && (strlen($pattern) > $best[0] || (strlen($pattern) === $best[0] && $allow))) {
                $best = [strlen($pattern), $allow];
            }
        }

        return $best[1];
    }

    private function time(): bool
    {
        return microtime(true) < $this->deadline;
    }
}

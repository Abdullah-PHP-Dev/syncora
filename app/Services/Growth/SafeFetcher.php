<?php

namespace App\Services\Growth;

use Illuminate\Support\Facades\Http;

/**
 * The only way the analysis touches a user-submitted address (SSRF protection):
 * http(s) on default ports, host names only, every DNS answer public, and the connection pinned to
 * the address that was checked (no DNS rebinding). Redirects are followed by hand so each hop passes
 * the same checks. Text only, size- and time-limited, no cookies, no proxy, no credentials.
 */
class SafeFetcher
{
    public function __construct(private UrlInspector $urls, private HostResolver $dns) {}

    /**
     * @return array{ok: bool, error: ?string, status: int, url: string, type: string, body: string, truncated: bool, ms: int, robots: string}
     *  error: blocked | dns | unreachable | redirects | type | null. `ok` = a 2xx answer.
     *
     * @param  null|callable(string): bool  $allow  asked before every hop (robots.txt)
     */
    public function get(string $url, string $method = 'GET', ?int $timeout = null, ?callable $allow = null): array
    {
        $result = ['ok' => false, 'error' => null, 'status' => 0, 'url' => $url, 'type' => '', 'body' => '', 'truncated' => false, 'ms' => 0, 'robots' => ''];
        $config = config('growth.crawl');
        for ($hop = 0; $hop <= $config['max_redirects']; $hop++) {
            $safe = $this->urls->normalize($url);
            if (! $safe) {
                return ['error' => 'blocked'] + $result;
            }
            if ($allow && ! $allow($safe)) {
                return ['error' => 'robots'] + $result;
            }
            $host = parse_url($safe, PHP_URL_HOST);
            $address = $this->dns->publicAddress($host);
            if (! $address) {
                return ['error' => 'dns', 'url' => $safe] + $result;
            }
            $sink = new BoundedStream($config['max_bytes']);
            $head = $response = null;
            $started = microtime(true);
            $pin = $host.':'.(str_starts_with($safe, 'https:') ? 443 : 80).':'.(str_contains($address, ':') ? '['.$address.']' : $address);
            try {
                $response = Http::withUserAgent($config['user_agent'])
                    ->withHeaders(['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,text/plain;q=0.8', 'Accept-Language' => 'en,ar;q=0.8'])
                    ->connectTimeout($config['connect_timeout'])->timeout($timeout ?? $config['timeout'])
                    ->withOptions($this->options([
                        'allow_redirects' => false, 'proxy' => '', 'cookies' => false, 'sink' => $sink,
                        'on_headers' => function ($r) use (&$head) {
                            $head = $r;
                            $type = strtolower($r->getHeaderLine('Content-Type'));
                            if ($r->getStatusCode() < 300 && $type !== '' && ! self::isText($type)) {
                                throw new \RuntimeException('type');
                            }
                        },
                        'curl' => [CURLOPT_RESOLVE => [$pin], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS],
                    ]))->send($method, $safe);
                $head = $response->toPsrResponse();
            } catch (\Throwable $e) {
                // Stopped by our own limits: the status and headers are known, and the part that was read is usable.
                if (! $head || ! ($sink->full || ! self::isText(strtolower($head->getHeaderLine('Content-Type'))))) {
                    return ['error' => 'unreachable', 'url' => $safe, 'ms' => self::ms($started)] + $result;
                }
            }
            $status = $head->getStatusCode();
            $type = strtolower($head->getHeaderLine('Content-Type'));
            $location = $head->getHeaderLine('Location');
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== '') {
                $url = self::absolute($location, $safe) ?? '';

                continue;
            }
            $sink->rewind();
            $body = $sink->getContents();
            if ($body === '' && $response) {
                $body = $response->body();
            }
            $text = $type === '' || self::isText($type);

            return [
                'ok' => $status >= 200 && $status < 300 && $text, 'error' => $text ? null : 'type', 'status' => $status, 'url' => $safe, 'type' => $type,
                'body' => $text && $method !== 'HEAD' ? $body : '', 'truncated' => $sink->full, 'ms' => self::ms($started),
                'robots' => strtolower($head->getHeaderLine('X-Robots-Tag')),
            ];
        }

        return ['error' => 'redirects'] + $result;
    }

    /** A link as an absolute URL (without its fragment), or null for mailto:, javascript: and the like. */
    public static function absolute(string $link, string $base): ?string
    {
        $link = trim(preg_replace('/#.*$/s', '', trim($link)));
        if ($link === '') {
            return null;
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $link)) {
            return preg_match('~^https?://~i', $link) ? $link : null;
        }
        $parts = parse_url($base);
        $root = $parts['scheme'].'://'.$parts['host'];
        if (str_starts_with($link, '//')) {
            return $parts['scheme'].':'.$link;
        }
        if ($link[0] === '?') {
            return $root.($parts['path'] ?? '/').$link;
        }
        [$path, $query] = array_pad(explode('?', $link, 2), 2, null);
        if ($path[0] !== '/') {
            $path = preg_replace('~[^/]*$~', '', $parts['path'] ?? '/').$path;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }

        return $root.'/'.ltrim(implode('/', $segments), '/').($query !== null ? '?'.$query : '');
    }

    /** Faked responses cannot write to a custom stream, so tests drop the sink here. */
    protected function options(array $options): array
    {
        return $options;
    }

    private static function isText(string $type): bool
    {
        return (bool) preg_match('~^(text/(html|plain|xml)|application/(xhtml\+xml|xml|rss\+xml))~', $type);
    }

    private static function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}

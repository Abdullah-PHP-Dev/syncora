<?php

namespace App\Services\Growth;

/** Turns what someone typed into a safe, normalized address and tells a website from a social profile. */
class UrlInspector
{
    /** platform => [domains, paths that are not a profile] */
    private const PLATFORMS = [
        'instagram' => [['instagram.com', 'instagr.am'], 'p|reel|reels|explore|stories|accounts|tv|share'],
        'facebook' => [['facebook.com', 'fb.com', 'fb.me'], 'sharer|sharer\.php|share|share\.php|dialog|plugins|tr|login|groups|events|watch|hashtag|policies|help|photo|photo\.php|permalink\.php|story\.php'],
        'tiktok' => [['tiktok.com'], 'share|embed|tag|music|discover|explore|legal'],
        'linkedin' => [['linkedin.com'], 'shareArticle|sharing|share|feed|posts|pulse|jobs|login'],
        'youtube' => [['youtube.com', 'youtu.be'], 'watch|embed|shorts|playlist|results|redirect|iframe_api|v|live|t'],
        'x' => [['x.com', 'twitter.com'], 'intent|share|home|hashtag|search|i|widgets\.js|privacy|tos'],
        'snapchat' => [['snapchat.com'], 'scan|share|p|lens|discover|unlock'],
        'threads' => [['threads.net', 'threads.com'], 'intent|search'],
        'pinterest' => [['pinterest.com', 'pin.it'], 'pin|search|ideas|today'],
    ];

    private const RESERVED = '/(^|\.)(localhost|local|localdomain|internal|intranet|lan|home|corp|private|test|example|invalid|onion|arpa)$/i';

    /** @return array{url: string, hash: string, source: string, platform: ?string, handle: ?string}|null */
    public function inspect(?string $input): ?array
    {
        $url = $this->normalize($input);
        if (! $url) {
            return null;
        }
        $platform = $this->platformOf($url);
        $profile = $platform ? $this->profile($url) : null;
        // A post, a share link or the platform's own home page is not a business profile.
        if ($platform && ! $profile) {
            return null;
        }

        return [
            'url' => $profile['url'] ?? $url,
            'hash' => self::hash($profile['url'] ?? $url),
            'source' => $platform ? 'social' : 'website',
            'platform' => $platform,
            'handle' => $profile['handle'] ?? null,
        ];
    }

    public static function hash(string $url): string
    {
        return hash('sha256', preg_replace('~^https?://(www\.)?~', '', rtrim($url, '/')));
    }

    /** http(s), a public-looking host name, default ports, no credentials, no fragment or tracking parameters. */
    public function normalize(?string $input): ?string
    {
        $input = trim((string) $input);
        if ($input === '' || strlen($input) > 2048 || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $input)) {
            return null;
        }
        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $input)) {
            // "javascript:..." / "mailto:..." are schemes; "shop.com:8080" is a host with a port.
            if (str_starts_with($input, '/') || preg_match('/^[a-z][a-z0-9+-]*:(?!\d)/i', $input)) {
                return null;
            }
            $input = 'https://'.$input;
        }
        // parse_url() damages non-ASCII bytes: encode an international host name and path first.
        if (preg_match('/[^\x20-\x7e]/', $input) && preg_match('~^([a-z]+://)([^/?#]+)(.*)$~isu', $input, $m)) {
            $host = idn_to_ascii($m[2], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $input = $m[1].($host ?: $m[2]).preg_replace_callback('/[^\x20-\x7e]+/u', fn ($c) => rawurlencode($c[0]), $m[3]);
        }
        $parts = parse_url($input);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! $parts || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80))) {
            return null;
        }
        $host = self::host($parts['host'] ?? '');
        if (! $host) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        $query = array_filter($query, fn ($key) => ! preg_match('/^(utm_|fbclid$|gclid$|igsh|igshid$|mc_|ref$|_t$|_r$|si$)/i', (string) $key), ARRAY_FILTER_USE_KEY);
        $path = preg_replace('~/{2,}~', '/', $parts['path'] ?? '/');

        return $scheme.'://'.$host.($path === '' ? '/' : $path).($query ? '?'.http_build_query($query) : '');
    }

    /** The ASCII host name, or null for IP addresses, single labels and reserved names. */
    public static function host(string $host): ?string
    {
        $host = rtrim(mb_strtolower($host), '.');
        if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host)) {
            $host = (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        $label = '[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?';
        // The last label must contain a letter, so 127.0.0.1, 2130706433 and 0x7f.1 are refused here already.
        $valid = strlen($host) <= 253 && preg_match('/^('.$label.'\.)+(xn--[a-z0-9-]+|[a-z]{2,63})$/D', $host) && ! preg_match(self::RESERVED, $host);

        return $valid ? $host : null;
    }

    public function platformOf(string $url): ?string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        foreach (self::PLATFORMS as $platform => [$domains]) {
            foreach ($domains as $domain) {
                if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                    return $platform;
                }
            }
        }

        return null;
    }

    /** A short name read from the address alone: "nice-one.com.sa" => "Nice One", a profile => "@handle". Null when it holds no name. */
    public function displayName(string $url): ?string
    {
        if ($this->platformOf($url)) {
            $handle = $this->profile($url)['handle'] ?? '';

            // Numeric page ids and YouTube channel ids are not names.
            return $handle === '' || ctype_digit($handle) || preg_match('/^UC[\w-]{22}$/', $handle) ? null : '@'.$handle;
        }
        $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        if (in_array($host, ['salla.sa', 'sites.google.com', 'linktr.ee'], true)) {
            // Shared hosts: the business is in the path, not in the domain.
            $segments = array_values(array_filter(explode('/', rawurldecode((string) parse_url($url, PHP_URL_PATH))), 'strlen'));
            $name = $host === 'sites.google.com' ? ($segments[0] ?? '') === 'view' ? $segments[1] ?? '' : '' : $segments[0] ?? '';
        } elseif (preg_match('/^([^.]+)\.(myshopify\.com|zid\.store|salla\.sa|wixsite\.com|wordpress\.com|blogspot\.com|webflow\.io|square\.site)$/', $host, $m)) {
            $name = $m[1];
        } else {
            $name = preg_match('/([^.]+)\.(?:(?:com|net|org|co|gov|edu|med|sch|ac)\.[a-z]{2}|[^.]+)$/', $host, $m) ? $m[1] : '';
        }
        if (str_starts_with($name, 'xn--')) {
            $name = (string) idn_to_utf8($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        return trim(mb_convert_case(str_replace(['-', '_'], ' ', $name), MB_CASE_TITLE)) ?: null;
    }

    /** A social link's platform, handle and clean URL - null for posts, share buttons and plain platform links. */
    public function profile(string $url): ?array
    {
        $url = $this->normalize($url);
        $platform = $url ? $this->platformOf($url) : null;
        if (! $platform) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', rawurldecode((string) parse_url($url, PHP_URL_PATH))), 'strlen'));
        $first = $segments[0] ?? '';
        if ($first === '') {
            return null;
        }
        if ($platform === 'facebook' && $first === 'profile.php') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $id = $query['id'] ?? '';

            return is_string($id) && ctype_digit($id) ? ['platform' => $platform, 'handle' => $id, 'url' => 'https://www.facebook.com/profile.php?id='.$id] : null;
        }
        if (preg_match('/^('.self::PLATFORMS[$platform][1].')$/i', $first)) {
            return null;
        }
        // These platforms put the name in the second segment.
        $prefixes = ['linkedin' => ['company', 'in', 'school', 'showcase'], 'youtube' => ['channel', 'c', 'user'], 'snapchat' => ['add', '@'], 'facebook' => ['pages', 'people', 'p', 'pg']][$platform] ?? [];
        $keep = in_array(strtolower($first), $prefixes, true) ? 2 : 1;
        if (($platform === 'linkedin' && $keep === 1) || ($platform === 'tiktok' && ! str_starts_with($first, '@')) || ! isset($segments[$keep - 1])) {
            return null;
        }
        $handle = ltrim($segments[$keep - 1], '@');
        if ($handle === '' || mb_strlen($handle) > 100) {
            return null;
        }
        if ($platform === 'facebook' && in_array(strtolower($first), ['pages', 'people'], true)) {
            $keep = min(3, count($segments));
        }
        $host = parse_url($url, PHP_URL_HOST);

        return ['platform' => $platform, 'handle' => $handle, 'url' => 'https://'.$host.'/'.implode('/', array_map(fn ($s) => str_replace('%40', '@', rawurlencode($s)), array_slice($segments, 0, $keep)))];
    }
}

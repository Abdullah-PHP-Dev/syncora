<?php

namespace App\Services\Growth;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;

/** Reads one HTML page into a small array of facts. The HTML itself is never stored or sent anywhere. */
class PageReader
{
    /** Product and service detail addresses, including Salla (/p123456) and Zid (/products/...). */
    private const ITEM_PATH = '~/(products?|services?|shop|store|item|solutions?|منتج|منتجات|خدمة|خدمات|الخدمات|المنتجات)/[^/]{2,}~iu';

    private const PRICE = '/(?:(?:SAR|SR|USD|AED|KWD|QAR|BHD|OMR|EGP|GBP|EUR|[$€£])\s?\d[\d,]*(?:\.\d{1,2})?|\d[\d,]*(?:\.\d{1,2})?\s?(?:SAR|SR|USD|AED|KWD|QAR|BHD|OMR|EGP|EUR|ر\.?\s?س|ريال|درهم))(?![\p{L}\d])/u';

    public function __construct(private UrlInspector $urls) {}

    public function read(string $html, string $url, string $kind, string $contentType = ''): array
    {
        // Neighbouring blocks would otherwise run together in the extracted text.
        $html = preg_replace('~<(?=/?(?:div|p|h[1-6]|li|br|td|section|article|small|dt|dd|a|button)\b)~i', ' <', $this->utf8($html, $contentType));
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $x = new DOMXPath($dom);

        $entities = $this->structuredData($x);
        foreach (iterator_to_array($x->query('//script|//style|//noscript|//template|//svg|//comment()')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $meta = [];
        foreach ($x->query('//meta[@content]') as $node) {
            $key = strtolower($node->getAttribute('name') ?: $node->getAttribute('property'));
            if ($key !== '') {
                $meta[$key] ??= $this->clean($node->getAttribute('content'), 600);
            }
        }
        $headings = fn (string $tag, int $max) => array_slice(array_values(array_unique(array_filter(array_map(fn ($n) => $this->clean($n->textContent, 140), iterator_to_array($x->query('//'.$tag)))))), 0, $max);
        $links = $this->links($x, $url);
        $text = $this->clean($x->query('//body')->item(0)?->textContent ?? '', 200_000);

        return [
            'url' => $url, 'kind' => $kind,
            'title' => $this->clean($x->query('//head/title')->item(0)?->textContent ?? $x->query('//title')->item(0)?->textContent ?? '', 400),
            'description' => $meta['description'] ?? '',
            'canonical' => $x->query('//link[translate(@rel,"CANOIL","canoil")="canonical"]/@href')->item(0)?->nodeValue ?: null,
            'noindex' => str_contains(strtolower($meta['robots'] ?? ''), 'noindex'),
            'viewport' => isset($meta['viewport']),
            'lang' => substr(strtolower($x->query('/html/@lang')->item(0)?->nodeValue ?? ''), 0, 5) ?: null,
            'h1_count' => $x->query('//h1')->length,
            'h1' => $headings('h1', 3), 'h2' => $headings('h2', 12), 'h3' => $headings('h3', 12),
            'images' => $x->query('//img')->length,
            'images_without_alt' => $x->query('//img[not(@alt)]')->length,
            'og' => array_filter(['title' => $meta['og:title'] ?? null, 'description' => $meta['og:description'] ?? null, 'image' => isset($meta['og:image']) ? '1' : null, 'site_name' => $meta['og:site_name'] ?? null]),
            'schema_types' => array_slice(array_values(array_unique(array_merge(...array_map(fn ($e) => $e['types'], $entities ?: [['types' => []]])))), 0, 20),
            'organization' => $this->organization($entities),
            'items' => $this->items($entities, $links, $x, $url, $kind),
            'social' => $this->social($entities, $links),
            'contact' => $this->contact($entities, $links),
            'internal' => array_slice(array_values(array_filter($links, fn ($l) => $l['internal'])), 0, 150),
            'words' => preg_match_all('/[\p{L}\p{N}]{2,}/u', $text),
            'text' => Str::limit($text, $kind === 'home' ? 1400 : 700, ''),
        ];
    }

    private function utf8(string $html, string $contentType): string
    {
        $charset = preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m) || preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($html, 0, 4096), $m) ? strtolower($m[1]) : 'utf-8';
        if ($charset !== 'utf-8' && $charset !== 'utf8') {
            $html = @iconv($charset, 'UTF-8//IGNORE', $html) ?: $html;
        }

        return mb_scrub($html, 'UTF-8');
    }

    private function clean(mixed $text, int $max = 300): string
    {
        $text = is_scalar($text) ? html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';

        return Str::limit(trim(preg_replace('/[\s\x{00A0}\x{200B}-\x{200F}\x{202A}-\x{202E}]+/u', ' ', $text) ?? ''), $max, '');
    }

    /** JSON-LD entities, flattened (@graph and nested ones included). @return array<int, array{types: string[], data: array}> */
    private function structuredData(DOMXPath $x): array
    {
        $found = [];
        $walk = function ($node, int $depth) use (&$walk, &$found) {
            if (! is_array($node) || $depth > 6 || count($found) >= 200) {
                return;
            }
            if (isset($node['@type'])) {
                $types = array_values(array_filter((array) $node['@type'], 'is_string'));
                $found[] = ['types' => array_map(fn ($t) => mb_substr(preg_replace('~^.*[/#:]~', '', $t), 0, 40), $types), 'data' => $node];
            }
            foreach ($node as $child) {
                $walk($child, $depth + 1);
            }
        };
        foreach ($x->query('//script[@type="application/ld+json"]') as $script) {
            $walk(json_decode(trim($script->textContent), true), 0);
        }

        return $found;
    }

    private function organization(array $entities): ?array
    {
        foreach ($entities as ['types' => $types, 'data' => $data]) {
            // Any type with a name and a way to reach it: schema.org has hundreds of business types (Bakery, Dentist...).
            $isOrganization = preg_grep('/Organization$|Business$|^(Corporation|Brand)$/', $types)
                || (array_intersect_key($data, ['address' => 1, 'telephone' => 1]) && ! preg_grep('/^(Person|Event|Place|PostalAddress|ContactPoint|Product|Service|JobPosting|.*Page|WebSite)$/', $types));
            if (! $types || ! $isOrganization || $this->clean($data['name'] ?? '') === '') {
                continue;
            }
            $address = $data['address'] ?? null;
            $address = isset($address[0]) && is_array($address) ? $address[0] : $address;
            $part = fn ($v) => $this->clean(is_array($v) ? ($v['name'] ?? '') : $v, 120);

            return array_filter([
                'type' => $types[0], 'name' => $this->clean($data['name'], 120), 'description' => $this->clean($data['description'] ?? '', 500),
                'city' => is_array($address) ? $part($address['addressLocality'] ?? '') : '',
                'country' => is_array($address) ? $part($address['addressCountry'] ?? '') : '',
                'address' => is_array($address) ? $part($address['streetAddress'] ?? '') : $part($address),
                'area' => $part(is_array($data['areaServed'] ?? null) && isset($data['areaServed'][0]) ? $data['areaServed'][0] : ($data['areaServed'] ?? '')),
                'hours' => isset($data['openingHours']) || isset($data['openingHoursSpecification']) ? '1' : '',
            ]);
        }

        return null;
    }

    private function links(DOMXPath $x, string $url): array
    {
        $home = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        $links = [];
        foreach ($x->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            $absolute = SafeFetcher::absolute($href, $url);
            $text = $this->clean($a->textContent, 120) ?: $this->clean($a->getAttribute('aria-label') ?: $a->getAttribute('title'), 120);
            $key = $absolute ?? $href;
            $name = $absolute && $this->isItem($absolute) ? $this->cardName($x, $a) : null;
            if (isset($links[$key])) {
                $links[$key]['text'] = $links[$key]['text'] ?: $text;
                $links[$key]['name'] = $links[$key]['name'] ?: $name;

                continue;
            }
            if ($href === '' || count($links) >= 600 || strlen($key) > 1000) {
                continue;
            }
            $links[$key] = ['url' => $key, 'text' => $text, 'name' => $name, 'internal' => $absolute && preg_replace('/^www\./', '', strtolower((string) parse_url($absolute, PHP_URL_HOST))) === $home,
                'price' => $absolute && $this->isItem($absolute) ? $this->priceNear($a) : null];
        }

        return array_values($links);
    }

    private function isItem(string $url): bool
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));

        return preg_match(self::ITEM_PATH, $path) || preg_match('~/p\d{5,}/?$~', $path);
    }

    /** A linked card's title: its heading or bold text, else its first piece of text. */
    private function cardName(DOMXPath $x, DOMElement $a): ?string
    {
        foreach (['.//h2|.//h3|.//h4|.//h5|.//strong|.//b', './/text()[normalize-space()]'] as $query) {
            foreach ($x->query($query, $a) as $node) {
                if (mb_strlen($name = $this->clean($node->textContent, 120)) >= 3) {
                    return $name;
                }
            }
        }

        return null;
    }

    /** A price shown in the same small card as the link. */
    private function priceNear(DOMElement $a): ?string
    {
        $node = $a;
        for ($i = 0; $i < 4 && $node instanceof DOMElement; $i++, $node = $node->parentNode) {
            $text = $this->clean($node->textContent, 400);
            if (mb_strlen($text) >= 300) {
                return null;
            }
            if (preg_match_all(self::PRICE, $text, $m)) {
                // Two different prices (old and new) are ambiguous: show none rather than the wrong one.
                return count(array_unique($m[0])) === 1 ? trim($m[0][0]) : null;
            }
        }

        return null;
    }

    private function items(array $entities, array $links, DOMXPath $x, string $url, string $kind): array
    {
        $items = [];
        $add = function (array $item) use (&$items) {
            $key = mb_strtolower($item['name']);
            if (mb_strlen($item['name']) >= 3 && mb_strlen($item['name']) <= 100 && count($items) < 15) {
                $items[$key] = array_filter($items[$key] ?? []) + $item;
            }
        };
        foreach ($entities as ['types' => $types, 'data' => $data]) {
            if (! array_intersect($types, ['Product', 'ProductGroup', 'Service', 'SoftwareApplication', 'Course', 'MenuItem'])) {
                continue;
            }
            $offer = $data['offers'] ?? null;
            $offer = is_array($offer) && isset($offer[0]) ? $offer[0] : $offer;
            $price = is_array($offer) ? ($offer['price'] ?? null) : null;
            $link = is_string($data['url'] ?? null) ? SafeFetcher::absolute($data['url'], $url) : null;
            $add([
                'name' => $this->clean($data['name'] ?? '', 120), 'description' => $this->clean($data['description'] ?? '', 200),
                'category' => $this->clean(is_string($data['category'] ?? null) ? $data['category'] : '', 80),
                'price' => is_numeric($price) && $price > 0 ? trim($price.' '.$this->clean($offer['priceCurrency'] ?? '', 5)) : null,
                'url' => $link, 'source' => 'structured',
            ]);
        }
        foreach ($links as $link) {
            if ($link['internal'] && $this->isItem($link['url']) && ! preg_match('/^(read more|learn more|view|shop now|details|buy|add to cart|see all|more|المزيد|اقرأ المزيد|عرض|تسوق|التفاصيل|اشتر)/iu', $link['text'])
                && ! preg_match('~/(category|categories|cart|login|all)(/|$)~i', $link['url'])) {
                // The card's text often ends with its price.
                $name = trim(str_replace((string) $link['price'], '', $link['name'] ?? ''));
                $add(['name' => $name, 'description' => '', 'category' => '', 'price' => $link['price'], 'url' => $link['url'], 'source' => 'link']);
            }
        }
        if (! $items && in_array($kind, ['services', 'products'], true)) {
            foreach ($x->query('//main//h3|//section//h3|//article//h3|//main//h2') as $heading) {
                $name = $this->clean($heading->textContent, 120);
                $next = $heading->nextElementSibling;
                if (mb_strlen($name) <= 60 && $next && strtolower($next->nodeName) === 'p') {
                    $add(['name' => $name, 'description' => $this->clean($next->textContent, 200), 'category' => '', 'price' => null, 'url' => $url, 'source' => 'heading']);
                }
            }
        }

        if (! $items && $kind === 'home') {
            foreach ($this->storeCategories($links, $url) as $link) {
                $add(['name' => $link['text'], 'description' => '', 'category' => '', 'price' => null, 'url' => $link['url'], 'source' => 'category']);
            }
        }

        return array_values($items);
    }

    /** An online store's main categories: links (in menu order) that have subcategories below them. Only on sites with a cart, orders or wishlist. */
    private function storeCategories(array $links, string $url): array
    {
        $paths = [];
        foreach ($links as $link) {
            if ($link['internal']) {
                $paths[rtrim(rawurldecode((string) parse_url($link['url'], PHP_URL_PATH)), '/')] ??= $link;
            }
        }
        if (! preg_grep('~/(cart|basket|checkout|orders|wishlist|favou?rites?)$~i', array_keys($paths))) {
            return [];
        }

        return array_filter($paths, fn ($link, $path) => $path !== '' && $path !== rtrim((string) parse_url($url, PHP_URL_PATH), '/')
            && ! preg_match('~^/[a-z]{2}(-[a-z]{2})?$|/(blogs?|news|help|support|about|account|profile|pages|policies|brands?)$~i', $path)
            && mb_strlen($link['text']) <= 40 && preg_grep('~^'.preg_quote($path, '~').'/[^/]+$~', array_keys($paths)), ARRAY_FILTER_USE_BOTH);
    }

    /** Profiles from JSON-LD sameAs and the page's own links, one per platform and handle. */
    private function social(array $entities, array $links): array
    {
        $candidates = [];
        foreach ($entities as ['data' => $data]) {
            foreach ((array) ($data['sameAs'] ?? []) as $same) {
                if (is_string($same)) {
                    $candidates[] = [$same, 'structured'];
                }
            }
        }
        foreach ($links as $link) {
            if (! $link['internal']) {
                $candidates[] = [$link['url'], 'link'];
            }
        }
        $profiles = [];
        foreach ($candidates as [$candidate, $source]) {
            if ($profile = $this->urls->profile($candidate)) {
                $profiles[$profile['platform'].':'.mb_strtolower($profile['handle'])] ??= $profile + ['source' => $source];
            }
        }

        return array_values($profiles);
    }

    private function contact(array $entities, array $links): array
    {
        $contact = ['emails' => [], 'phones' => [], 'whatsapp' => false];
        foreach ($entities as ['data' => $data]) {
            $contact['emails'][] = is_string($data['email'] ?? null) ? preg_replace('/^mailto:/i', '', $data['email']) : '';
            $contact['phones'][] = is_string($data['telephone'] ?? null) ? $data['telephone'] : '';
        }
        foreach ($links as $link) {
            if (preg_match('/^mailto:([^?]+)/i', $link['url'], $m)) {
                $contact['emails'][] = rawurldecode($m[1]);
            } elseif (preg_match('/^tel:([^?]+)/i', $link['url'], $m)) {
                $contact['phones'][] = rawurldecode($m[1]);
            } elseif (preg_match('~^https?://(wa\.me|(api|web|chat)\.whatsapp\.com)/~i', $link['url'])) {
                $contact['whatsapp'] = true;
            }
        }
        $contact['emails'] = array_slice(array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', $contact['emails'])), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)))), 0, 3);
        $contact['phones'] = array_slice(array_values(array_unique(array_filter(array_map(fn ($p) => preg_replace('/[^\d+]/', '', $p), $contact['phones']), fn ($p) => strlen($p) >= 7 && strlen($p) <= 16))), 0, 3);

        return $contact;
    }
}

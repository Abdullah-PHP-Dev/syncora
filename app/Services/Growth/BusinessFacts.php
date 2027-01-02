<?php

namespace App\Services\Growth;

use App\Models\Growth\GrowthAnalysis;
use Illuminate\Support\Str;

/** Who the business is, from what its own pages state - and the short list of facts the recommendations may cite. */
class BusinessFacts
{
    public function business(array $site): array
    {
        $pages = collect($site['pages']);
        $home = $pages[0];
        $org = $pages->pluck('organization')->filter()->first() ?? [];
        $contact = $pages->pluck('contact');
        // "Home | Acme" / "Acme - Bakery in Riyadh": the part that looks like the domain, else the first.
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+[|\-–—:•·]\s+/u', $home['title'])), fn ($p) => ! preg_match('/^(home|home ?page|الرئيسية|الصفحة الرئيسية)$/iu', $p)));
        $domain = Str::before(preg_replace('/^www\./', '', $site['host']), '.');
        $brand = collect($parts)->first(fn ($p) => str_contains(preg_replace('/[^a-z0-9]/', '', mb_strtolower($p)), preg_replace('/[^a-z0-9]/', '', $domain)) && mb_strlen($p) <= 60);

        return [
            'name' => $org['name'] ?? $home['og']['site_name'] ?? $brand ?? (isset($parts[0]) && mb_strlen($parts[0]) <= 60 ? $parts[0] : null) ?? $site['host'],
            'type' => in_array($org['type'] ?? null, [null, 'Organization', 'Corporation', 'LocalBusiness', 'Brand'], true) ? null : trim(preg_replace('/(?<!^)([A-Z])/', ' $1', $org['type'])),
            'description' => $home['description'] ?: ($org['description'] ?? $home['og']['description'] ?? null),
            'location' => trim(implode(', ', array_unique(array_filter([$org['city'] ?? null, $org['country'] ?? null])))) ?: ($org['address'] ?? null),
            'area' => $org['area'] ?? null,
            'hours' => isset($org['hours']),
            'emails' => $contact->pluck('emails')->flatten()->unique()->take(2)->values()->all(),
            'phones' => $contact->pluck('phones')->flatten()->unique()->take(2)->values()->all(),
            'whatsapp' => $contact->contains('whatsapp', true),
            'language' => $home['lang'],
            'offerings' => $pages->contains(fn ($p) => $p['items'] || in_array($p['kind'], ['services', 'products'], true)),
        ];
    }

    /** Up to five items: structured data first, then items with a price, then links. */
    public function products(array $site): array
    {
        $rank = ['structured' => 0, 'link' => 1, 'heading' => 2, 'category' => 3];

        $self = mb_strtolower($this->business($site)['name']);

        return collect($site['pages'])->pluck('items')->flatten(1)
            ->reject(fn ($i) => mb_strtolower($i['name']) === $self)
            ->sortBy(fn ($i) => $rank[$i['source']] * 2 + (empty($i['price']) ? 1 : 0))
            ->unique(fn ($i) => mb_strtolower($i['name']))
            ->unique(fn ($i) => ($i['source'] === 'link' ? $i['url'] : null) ?? $i['name'])
            ->take((int) config('growth.products'))->values()->all();
    }

    public function social(array $site): array
    {
        return collect($site['pages'])->pluck('social')->flatten(1)
            ->unique(fn ($p) => $p['platform'].':'.mb_strtolower($p['handle']))
            // More than two accounts of one platform are usually other people's (testimonials, partners).
            ->groupBy('platform')->flatMap->take(2)->take(12)->values()->all();
    }

    /** Citable facts in the report's language, id => sentence. Recommendations must name the ids they rest on. */
    public function facts(GrowthAnalysis $analysis): array
    {
        $say = fn (string $key, array $with = []) => trans('growth.'.$key, $with, $analysis->locale);
        $list = fn (iterable $items) => collect($items)->join($say('separator'));
        $facts = [];
        foreach ($analysis->result('seo')['checks'] ?? [] as $check) {
            if (in_array($check['status'], ['fail', 'warning'], true)) {
                $facts['seo.'.$check['key']] = $say('checks.'.$check['key'].'.'.$check['message'], array_filter($check['params'], 'is_scalar'));
            }
        }
        $website = $analysis->source === 'website';
        if ($profiles = $analysis->result('social')['profiles'] ?? []) {
            $platforms = $list(collect($profiles)->pluck('platform')->unique()->map(fn ($p) => $say('platforms.'.$p)));
            $facts['social.profiles'] = $say($website ? 'facts.profiles_website' : 'facts.profile_submitted', ['platforms' => $platforms]);
        } elseif ($website && $analysis->modules->firstWhere('module', 'social')?->status === 'completed') {
            $facts['social.none'] = $say('facts.no_profiles');
        }
        $business = $analysis->result('discovery')['business'] ?? [];
        if (! empty($business['whatsapp'])) {
            $facts['contact.whatsapp'] = $say('facts.whatsapp');
        }
        $direct = array_filter(['email' => ! empty($business['emails']), 'phone' => ! empty($business['phones'])]);
        if ($direct) {
            $facts['contact.direct'] = $say('facts.'.implode('_', array_keys($direct)));
        } elseif ($website && $business && empty($business['whatsapp'])) {
            $facts['contact.none'] = $say('facts.no_contact');
        }
        if ($items = $analysis->result('products')['items'] ?? []) {
            $facts['offer.items'] = $say('facts.items', ['items' => $list(array_column($items, 'name'))]);
        }
        $speed = $analysis->result('pagespeed')['score'] ?? null;
        if ($speed !== null && $speed < 50) {
            $facts['site.slow'] = $say('facts.slow', ['score' => $speed]);
        }

        return $facts;
    }
}

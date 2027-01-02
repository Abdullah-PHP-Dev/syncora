<?php

namespace Tests\Feature\Growth;

use App\Models\Growth\GrowthAnalysis;
use App\Models\User;
use App\Services\Growth\GrowthAnalyzer;
use App\Services\Growth\HostResolver;
use App\Services\Growth\SafeFetcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Permission\Models\Role;
use Tests\Feature\Support\Concerns\CreatesSupportModuleTables;

trait GrowthFixtures
{
    use CreatesSupportModuleTables;

    private const AI = 'generativelanguage.googleapis.com/*';

    private User $user;

    private function growthSetUp(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $this->createSupportModuleTables();
        if (! Schema::hasColumn('users', 'mobile')) {
            Schema::table('users', fn ($table) => $table->string('mobile')->nullable());
        }
        (require database_path('migrations/2027_01_02_100000_create_growth_analysis_tables.php'))->up();
        foreach (['admin', 'seller', 'customer_support'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Sleep::fake();
        Http::preventStrayRequests();
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            protected function lookup(string $host): array
            {
                return ['rebind.shop' => ['93.184.216.34', '10.0.0.5'], 'internal.shop' => ['169.254.169.254'], 'gone.shop' => []][$host] ?? ['93.184.216.34'];
            }
        });
        // Faked responses can't write into the size-limited stream.
        $this->app->bind(SafeFetcher::class, fn ($app) => new class($app->make(\App\Services\Growth\UrlInspector::class), $app->make(HostResolver::class)) extends SafeFetcher
        {
            protected function options(array $options): array
            {
                return array_diff_key($options, ['sink' => 1]);
            }
        });
        $this->user = $this->seller();
    }

    private function seller(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole('seller');

        return $user;
    }

    private function aiKey(): void
    {
        if (! Schema::hasTable('admin_settings')) {
            (require database_path('migrations/2026_06_19_224417_admin_setting.php'))->up();
        }
        DB::table('admin_settings')->insert(['key' => 'gemini_api_key', 'value' => 'test-key']);
        \App\Support\Settings::forgetRequestCache();
    }

    private function page(string $body, string $head = ''): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response('<!doctype html><html lang="en"><head>'.$head.'</head><body>'.$body.'</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** A small bakery site; $ai is the Gemini answer. */
    private function fakeSite(mixed $ai = null, array $more = []): void
    {
        $text = str_repeat('Fresh bread and cakes baked every morning for families and offices. ', 15);
        $ld = '<script type="application/ld+json">{"@graph":[{"@type":"Bakery","name":"Acme Bakery","description":"Bakery in Riyadh","telephone":"+966 11 555 0000","address":{"@type":"PostalAddress","addressLocality":"Riyadh","addressCountry":"SA"},"sameAs":["https://www.instagram.com/acmebakery/","https://twitter.com/intent/tweet?text=x"]},{"@type":"Product","name":"Sourdough","offers":{"price":"25","priceCurrency":"SAR"}}]}</script>';
        Http::fake($more + [
            'acme.shop/robots.txt' => Http::response("User-agent: *\nDisallow: /private\n", 200, ['Content-Type' => 'text/plain']),
            'acme.shop/sitemap.xml' => Http::response('', 404),
            'acme.shop/' => $this->page('<h1>Acme</h1><h2>Cakes</h2><img src=a.png><img src=b.png alt="Cake"><a href="/about">About us</a><a href="/services">Services</a><a href="/products">Shop</a><a href="/contact">Contact</a>'
                .'<a href="/private/x">Secret</a><a href="/missing">Old offer</a><a href="https://facebook.com/sharer.php?u=x">Share</a><a href="https://www.tiktok.com/@acme">TikTok</a>'
                .implode('', array_map(fn ($i) => "<a href=\"/products/cake-$i\"><h3>Cake $i</h3><p>Nice</p><span>SAR 5$i</span></a>", range(1, 8))).'<p>'.$text.'</p>',
                '<title>Acme Bakery | Riyadh</title><meta name="viewport" content="width=device-width">'.$ld),
            'acme.shop/missing' => Http::response('gone', 404, ['Content-Type' => 'text/html']),
            'acme.shop/*' => $this->page('<h1>Page</h1><h2>Part</h2><p>'.$text.'</p>', '<title>Page</title><meta name="description" content="About the bakery"><meta name="viewport" content="x">'),
            self::AI => $ai ?? $this->aiAnswer(),
        ]);
    }

    private function aiAnswer(?array $recommendations = null, int $in = 2000, int $out = 600): \GuzzleHttp\Promise\PromiseInterface
    {
        $r = fn (string $feature, array $evidence, string $discovered = 'The website shows cakes.') => ['title' => 'Improve '.$feature, 'discovered' => $discovered, 'why' => 'It matters.', 'action' => 'Do it.', 'how' => 'Socialeaz helps.', 'feature' => $feature, 'priority' => 'medium', 'evidence' => $evidence];

        return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'summary' => 'Acme Bakery sells cakes in Riyadh.', 'industry' => 'Bakery', 'audience' => 'Families', 'market' => 'Riyadh', 'positioning' => '',
            'recommendations' => $recommendations ?? [
                $r('scheduler', ['social.profiles']), $r('seo', ['seo.description']), $r('crm', ['contact.direct']),
                $r('ads', ['made.up']),                                            // cites nothing real
                $r('email', ['offer.items'], 'You have 12000 followers.'),         // invents a number
                $r('teleport', ['offer.items']),                                   // no such feature
            ],
        ])]]]]], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]]);
    }

    private function analyse(string $url = 'acme.shop', ?User $user = null): GrowthAnalysis
    {
        config(['queue.default' => 'sync']); // steps are run by hand
        $analyzer = app(GrowthAnalyzer::class);
        $analysis = $analyzer->start($user ?? $this->user, $url, 'en');
        $this->assertNotNull($analysis);

        return $this->finish($analysis);
    }

    private function finish(GrowthAnalysis $analysis): GrowthAnalysis
    {
        $analyzer = app(GrowthAnalyzer::class);
        for ($i = 0; $i < 20 && $analyzer->step($analysis->id); $i++);

        return $analysis->fresh(['modules', 'usage']);
    }

    private function aiCalls(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'generativelanguage'))->count();
    }
}

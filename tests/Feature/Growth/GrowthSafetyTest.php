<?php

namespace Tests\Feature\Growth;

use App\Services\Growth\HostResolver;
use App\Services\Growth\SafeFetcher;
use App\Services\Growth\SiteCrawler;
use App\Services\Growth\UrlInspector;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** What the analysis may fetch (SSRF) and how addresses are understood. */
class GrowthSafetyTest extends TestCase
{
    use GrowthFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->growthSetUp();
    }

    public function test_addresses_are_normalized_and_dangerous_ones_refused(): void
    {
        $urls = new UrlInspector;
        $this->assertSame('https://shop.com/', $urls->normalize('Shop.com'));
        $this->assertSame('https://shop.com/a?x=1', $urls->normalize('https://SHOP.com//a?x=1&utm_source=z&fbclid=1#top'));
        $this->assertSame('https://xn--mgbh0fb.com/%D8%B9%D9%86', $urls->normalize('مثال.com/عن'));
        foreach (['', 'acme', 'my shop.com', 'javascript:alert(1)', 'mailto:a@b.com', 'ftp://a.com', 'file:///etc/passwd', 'http://localhost', 'http://127.0.0.1', 'http://2130706433', 'http://0x7f.1',
            'http://[::1]', 'http://169.254.169.254/latest/meta-data', 'http://metadata.google.internal', 'http://a.local', 'https://a.com:8443', 'http://u:p@a.com', "http://a.com\r\nHost: b", '//a.com', '/etc/passwd', 'http://a.com\\@b.com'] as $bad) {
            $this->assertNull($urls->normalize($bad), $bad);
        }
    }

    public function test_websites_and_social_profiles_are_told_apart(): void
    {
        $urls = new UrlInspector;
        $this->assertSame('website', $urls->inspect('acme.shop')['source']);
        foreach (['instagram.com/acme/?igsh=1' => ['instagram', 'acme'], 'https://www.tiktok.com/@acme' => ['tiktok', 'acme'], 'linkedin.com/company/acme/about' => ['linkedin', 'acme'],
            'https://m.facebook.com/profile.php?id=123' => ['facebook', '123'], 'youtube.com/@acme' => ['youtube', 'acme'], 'twitter.com/acme' => ['x', 'acme'], 'snapchat.com/add/acme' => ['snapchat', 'acme'],
            'threads.net/@acme' => ['threads', 'acme'], 'pinterest.com/acme' => ['pinterest', 'acme']] as $url => [$platform, $handle]) {
            $this->assertSame(['social', $platform, $handle], array_values(array_intersect_key($urls->inspect($url), ['source' => 1, 'platform' => 1, 'handle' => 1])), $url);
        }
        foreach (['instagram.com', 'instagram.com/p/abc', 'facebook.com/sharer.php?u=x', 'youtube.com/watch?v=1', 'x.com/intent/tweet'] as $notProfile) {
            $this->assertNull($urls->inspect($notProfile), $notProfile);
        }
        $this->assertSame('website', $urls->inspect('notinstagram.com/acme')['source']);
        $this->assertSame(UrlInspector::hash('http://www.acme.shop/'), UrlInspector::hash('https://acme.shop'));
    }

    public function test_a_short_name_is_read_from_the_address(): void
    {
        $urls = app(UrlInspector::class);
        foreach ([
            'https://niceonesa.com/ar' => 'Niceonesa', 'https://www.nice-one.com.sa/' => 'Nice One', 'https://shop.acme.co.uk/' => 'Acme',
            'https://my-store.myshopify.com/' => 'My Store', 'https://salla.sa/acme' => 'Acme', 'https://salla.sa/' => null,
            'https://www.instagram.com/niceonesa' => '@niceonesa', 'https://www.facebook.com/profile.php?id=61593075300084' => null,
            'https://www.youtube.com/channel/UCu8c7LeOLpt1pPlCrkHBKiw' => null,
            $urls->normalize('متجر.com') => 'متجر',
        ] as $url => $name) {
            $this->assertSame($name, $urls->displayName($url), $url);
        }
    }

    public function test_only_public_addresses_are_connected_to(): void
    {
        foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '172.16.0.1', '192.168.1.1', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2002:a00:1::'] as $private) {
            $this->assertFalse(HostResolver::isPublic($private), $private);
        }
        $this->assertTrue(HostResolver::isPublic('93.184.216.34'));
        $this->assertTrue(HostResolver::isPublic('2606:4700::1111'));

        Http::fake();
        $fetcher = app(SafeFetcher::class);
        foreach (['https://rebind.shop', 'https://internal.shop', 'https://gone.shop'] as $url) {
            $this->assertSame('dns', $fetcher->get($url)['error'], $url);
        }
        Http::assertNothingSent();
    }

    public function test_every_redirect_is_checked_again(): void
    {
        Http::fake([
            'a.shop/' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
            'b.shop/' => Http::response('', 301, ['Location' => 'https://internal.shop/']),
            'c.shop/' => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
            'loop.shop/*' => Http::response('', 302, ['Location' => '/again']),
            'pdf.shop/' => Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $fetcher = app(SafeFetcher::class);
        $this->assertSame('blocked', $fetcher->get('https://a.shop/')['error']);
        $this->assertSame('dns', $fetcher->get('https://b.shop/')['error']);
        $this->assertSame('blocked', $fetcher->get('https://c.shop/')['error']);
        $this->assertSame('redirects', $fetcher->get('https://loop.shop/')['error']);
        $this->assertSame(['type', ''], [($r = $fetcher->get('https://pdf.shop/'))['error'], $r['body']]);
        Http::assertNotSent(fn ($request) => preg_match('~169\.254|internal\.shop~', $request->url()) === 1);
    }

    public function test_the_size_limit_stops_a_download(): void
    {
        $stream = new \App\Services\Growth\BoundedStream(10);
        $this->assertSame(6, $stream->write('123456'));
        $this->assertSame(4, $stream->write('789012'));
        $this->assertTrue($stream->full);
        $this->assertSame(0, $stream->write('x'));
        $stream->rewind();
        $this->assertSame('1234567890', $stream->getContents());
    }

    public function test_robots_rules(): void
    {
        $rules = SiteCrawler::parseRobots("User-agent: *\nDisallow: /\n\nUser-agent: SocialeazBot\nDisallow: /a\nAllow: /a/ok\nDisallow: /*.pdf$\nSitemap: https://x.com/s.xml");
        $this->assertSame(['https://x.com/s.xml'], $rules['sitemaps']);
        $allowed = fn ($path) => SiteCrawler::allowed($rules['rules'], 'https://x.com'.$path);
        $this->assertSame([true, false, true, false], [$allowed('/'), $allowed('/a/b'), $allowed('/a/ok'), $allowed('/f.pdf')]);
    }
}

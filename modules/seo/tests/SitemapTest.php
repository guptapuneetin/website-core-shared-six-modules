<?php

declare(strict_types=1);

namespace Platform\Seo\Tests;

final class SitemapTest extends TestCase
{
    public function testBuildsValidXml(): void
    {
        $sitemap = $this->sitemap();
        $sitemap->add('/', '2026-01-05', 'daily', '1.0');
        $sitemap->add('/products/antibody', '2026-01-04');

        $xml = $sitemap->toXml();
        self::assertStringContainsString('<loc>https://example.com/</loc>', $xml);
        self::assertStringContainsString('<lastmod>2026-01-05</lastmod>', $xml);
        self::assertNotFalse(simplexml_load_string($xml), 'the document must parse');
    }

    public function testANoindexPageIsRefusedRatherThanListed(): void
    {
        $this->meta->set('/account', ['robots' => 'noindex, nofollow']);
        $sitemap = $this->sitemap();

        // Telling a crawler to index a page that tells it not to is a contradiction it
        // reports as an error.
        self::assertFalse($sitemap->add('/account'));
        self::assertSame(0, $sitemap->count());
    }

    public function testAPageExcludedFromTheSitemapIsRefused(): void
    {
        $this->meta->set('/internal', ['in_sitemap' => 0]);
        self::assertFalse($this->sitemap()->add('/internal'));
    }

    public function testAddReturnsFalseSoACallerCanCountWhatWasLeftOut(): void
    {
        $this->meta->set('/account', ['robots' => 'noindex']);
        $sitemap = $this->sitemap();

        // A caller building from a loop should be able to count exclusions rather than
        // assume everything went in.
        $added = $sitemap->addMany([
            ['path' => '/'], ['path' => '/account'], ['path' => '/products'],
        ]);
        self::assertSame(2, $added);
        self::assertSame(2, $sitemap->count());
    }

    public function testOnePageCannotBeListedTwice(): void
    {
        $sitemap = $this->sitemap();
        $sitemap->add('/products/antibody');
        $sitemap->add('/products/antibody/');
        // Building from several sources must not list one page twice.
        self::assertSame(1, $sitemap->count());
    }

    public function testStoredPriorityAndChangefreqAreUsedWhenNotGiven(): void
    {
        $this->meta->set('/products', ['priority' => '0.8', 'changefreq' => 'weekly']);
        $xml = $this->sitemap();
        $xml->add('/products');
        $out = $xml->toXml();

        self::assertStringContainsString('<priority>0.8</priority>', $out);
        self::assertStringContainsString('<changefreq>weekly</changefreq>', $out);
    }

    public function testAnInvalidPriorityOrChangefreqIsOmittedRatherThanPublished(): void
    {
        $sitemap = $this->sitemap();
        $sitemap->add('/x', '', 'often', '7');
        $xml = $sitemap->toXml();

        // An invalid value makes the whole document fail validation, which costs more than
        // the missing hint is worth.
        self::assertStringNotContainsString('changefreq', $xml);
        self::assertStringNotContainsString('priority', $xml);
        self::assertNotFalse(simplexml_load_string($xml));
    }

    public function testAnUnreadableLastmodIsOmitted(): void
    {
        $sitemap = $this->sitemap();
        $sitemap->add('/x', 'last Tuesday');
        self::assertStringNotContainsString('lastmod', $sitemap->toXml());
    }

    public function testUrlsAreEscapedSoTheDocumentStaysWellFormed(): void
    {
        $sitemap = $this->sitemap();
        $sitemap->add('/search/a&b');

        // An ampersand breaks the document, and a crawler reports a malformed sitemap and
        // ignores all of it.
        $xml = $sitemap->toXml();
        self::assertStringContainsString('&amp;', $xml);
        self::assertNotFalse(simplexml_load_string($xml));
    }

    public function testRobotsTxtPointsAtTheSitemap(): void
    {
        $robots = $this->sitemap()->robotsTxt();
        self::assertStringContainsString('Sitemap: https://example.com/sitemap.xml', $robots);
        self::assertStringContainsString('User-agent: *', $robots);
    }

    public function testRobotsTxtDoesNotBlockSignedInAreasByDefault(): void
    {
        // Blocking a path stops a crawler reading the noindex header on it, so the page can
        // still be indexed from an inbound link and now cannot be told not to be.
        $robots = $this->sitemap()->robotsTxt();
        self::assertStringNotContainsString('Disallow: /account', $robots);
    }

    public function testRobotsTxtBlocksOnlyWhatTheOwnerAsksFor(): void
    {
        $robots = $this->sitemap()->robotsTxt(['/search'], ['SomeBot']);
        self::assertStringContainsString('Disallow: /search', $robots);
        self::assertStringContainsString('User-agent: SomeBot', $robots);
    }

    public function testRobotsTxtCannotBeInjectedWithExtraDirectives(): void
    {
        // A newline in an agent name would let a caller append directives of their own.
        $robots = $this->sitemap()->robotsTxt([], ["GoodBot\nDisallow: /"]);
        self::assertSame(1, substr_count($robots, 'User-agent: GoodBot'));
        self::assertStringNotContainsString("GoodBot\nDisallow", $robots);
    }

    public function testAnEmptySiteUrlProducesNoUrls(): void
    {
        $sitemap = new \Platform\Seo\Sitemap($this->db, '', $this->clock);
        // Without a site URL every loc would be a relative path, which is invalid in a
        // sitemap and silently ignored by crawlers.
        self::assertFalse($sitemap->add('/'));
    }
}

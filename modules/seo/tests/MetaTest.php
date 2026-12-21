<?php

declare(strict_types=1);

namespace Platform\Seo\Tests;

use Platform\Seo\Meta;

final class MetaTest extends TestCase
{
    public function testGeneratedMetadataFallsBackToWhatThePageKnows(): void
    {
        $meta = $this->meta->forPath('/products/antibody', [
            'title' => 'Anti-CD3 antibody',
            'description' => 'A monoclonal antibody supplied lyophilised for research use.',
        ]);

        self::assertSame('Anti-CD3 antibody — Example Labs', $meta['title']);
        self::assertSame('https://example.com/products/antibody', $meta['canonical']);
    }

    public function testTheSiteNameIsNotAppendedTwice(): void
    {
        // "Example Labs — Example Labs" is the commonest title bug there is.
        $meta = $this->meta->forPath('/about', ['title' => 'About Example Labs']);
        self::assertSame('About Example Labs', $meta['title']);
    }

    public function testAStoredOverrideWins(): void
    {
        self::assertSame([], $this->meta->set('/products/antibody', [
            'title' => 'Anti-CD3 Monoclonal Antibody, 1 mg',
            'description' => 'Research-grade anti-CD3 monoclonal antibody, lyophilised, 1 mg vial.',
        ]));

        $meta = $this->meta->forPath('/products/antibody', ['title' => 'Generated title']);
        self::assertSame('Anti-CD3 Monoclonal Antibody, 1 mg', $meta['title']);
    }

    public function testSettingAnOverrideTwiceUpdatesRatherThanDuplicating(): void
    {
        $this->meta->set('/about', ['title' => 'First']);
        $this->meta->set('/about', ['title' => 'Second']);

        self::assertSame('Second', $this->meta->forPath('/about')['title']);
        self::assertCount(1, $this->meta->overrides());
    }

    public function testPathsAreNormalisedSoOnePageHasOneRow(): void
    {
        $this->meta->set('/products/antibody/', ['title' => 'Set with a trailing slash']);
        // Query strings are not part of a page's identity here; keeping them would create a
        // row per parameter combination.
        self::assertSame(
            'Set with a trailing slash',
            $this->meta->forPath('/products/antibody?utm_source=mail')['title']
        );
        self::assertSame('/', Meta::normalisePath(''));
        self::assertSame('/products/antibody', Meta::normalisePath('products/antibody/'));
    }

    public function testAnInvalidRobotsDirectiveIsRefused(): void
    {
        self::assertArrayHasKey('robots', $this->meta->set('/x', ['robots' => 'noindex, please']));
        self::assertSame([], $this->meta->set('/x', ['robots' => 'noindex, nofollow']));
    }

    public function testACanonicalMustBeAFullUrl(): void
    {
        self::assertArrayHasKey('canonical', $this->meta->set('/x', ['canonical' => '/relative/path']));
    }

    public function testALongTitleIsReportedNotTruncated(): void
    {
        $long = 'Anti-CD3 Monoclonal Antibody — Research Grade Reagent for Flow Cytometry and Immunoassay Work';
        $problems = $this->meta->problems([
            'title' => $long, 'description' => str_repeat('a ', 50), 'canonical' => 'https://example.com/x', 'robots' => '',
        ]);

        // Truncating produces "…Research Grade Reag", which is worse than a long title.
        self::assertCount(1, $problems);
        self::assertStringContainsString('will be cut', $problems[0]);
        self::assertStringContainsString((string)mb_strlen($long), $problems[0], 'says how long it is');
    }

    public function testAMissingDescriptionIsReportedWithItsConsequence(): void
    {
        $problems = $this->meta->problems([
            'title' => 'A fine title', 'description' => '', 'canonical' => 'https://example.com/x', 'robots' => '',
        ]);
        self::assertStringContainsString('arbitrary line', implode(' ', $problems));
    }

    public function testAShortDescriptionIsReported(): void
    {
        $problems = $this->meta->problems([
            'title' => 'A fine title', 'description' => 'Too short.',
            'canonical' => 'https://example.com/x', 'robots' => '',
        ]);
        self::assertStringContainsString('rarely says enough', implode(' ', $problems));
    }

    public function testAMissingCanonicalIsReported(): void
    {
        $problems = $this->meta->problems([
            'title' => 'A fine title', 'description' => str_repeat('a ', 50), 'canonical' => '', 'robots' => '',
        ]);
        self::assertStringContainsString('compete with each other', implode(' ', $problems));
    }

    public function testACompletePageHasNoProblems(): void
    {
        $problems = $this->meta->problems([
            'title'       => 'Anti-CD3 Monoclonal Antibody — Example Labs',
            'description' => 'Research-grade anti-CD3 monoclonal antibody, supplied lyophilised in a 1 mg vial '
                . 'for flow cytometry and immunoassay development.',
            'canonical'   => 'https://example.com/products/antibody',
            'robots'      => '',
        ]);
        self::assertSame([], $problems);
    }

    public function testHtmlInAStoredTitleIsStripped(): void
    {
        $this->meta->set('/x', ['title' => 'Title <script>alert(1)</script>']);
        self::assertSame('Title alert(1)', $this->meta->forPath('/x')['title']);
    }
}

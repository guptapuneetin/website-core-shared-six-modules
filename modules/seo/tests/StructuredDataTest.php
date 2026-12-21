<?php

declare(strict_types=1);

namespace Platform\Seo\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Seo\StructuredData;

final class StructuredDataTest extends BaseTestCase
{
    public function testProductWithoutAPriceHasNoOffer(): void
    {
        $schema = StructuredData::product([
            'name' => 'Anti-CD3 antibody', 'sku' => 'AB-100', 'url' => 'https://example.com/p/ab-100',
        ]);

        // A product marked available at a price nobody set is a claim the organisation did
        // not make, and for a price somebody may try to hold them to it.
        self::assertArrayNotHasKey('offers', $schema);
        self::assertSame('AB-100', $schema['sku']);
    }

    public function testAvailabilityIsOnlyPublishedWhenStated(): void
    {
        $schema = StructuredData::product([
            'name' => 'Anti-CD3 antibody', 'price' => 4500, 'currency' => 'INR',
        ]);
        // "InStock" by default is the single most common false claim in product markup.
        self::assertArrayHasKey('offers', $schema);
        self::assertArrayNotHasKey('availability', $schema['offers']);

        $withStock = StructuredData::product([
            'name' => 'Anti-CD3 antibody', 'price' => 4500, 'currency' => 'INR', 'availability' => 'in-stock',
        ]);
        self::assertSame('https://schema.org/InStock', $withStock['offers']['availability']);
    }

    public function testAPriceWithoutACurrencyIsNotPublished(): void
    {
        // A bare number is not a price; which currency it is in changes it by a factor of 80.
        $schema = StructuredData::product(['name' => 'A product', 'price' => 4500]);
        self::assertArrayNotHasKey('offers', $schema);
    }

    public function testEmptyFieldsAreOmittedRatherThanPublishedBlank(): void
    {
        $schema = StructuredData::organisation(['name' => 'Example Labs', 'url' => 'https://example.com']);
        self::assertSame(['@context', '@type', 'name', 'url'], array_keys($schema));
    }

    public function testInvalidUrlsAreDropped(): void
    {
        $schema = StructuredData::organisation([
            'name' => 'Example Labs',
            'url' => 'javascript:alert(1)',
            'same_as' => ['https://example.com/real', 'not-a-url', 'javascript:alert(2)'],
        ]);
        self::assertArrayNotHasKey('url', $schema);
        self::assertSame(['https://example.com/real'], $schema['sameAs']);
    }

    public function testFaqEntriesMissingAQuestionOrAnswerAreDropped(): void
    {
        $schema = StructuredData::faq([
            ['question' => 'Is this for research use?', 'answer' => 'Yes, research use only.'],
            ['question' => 'Half an entry', 'answer' => ''],
            ['answer' => 'An answer to nothing'],
        ]);
        self::assertCount(1, $schema['mainEntity']);
    }

    public function testAnEmptyFaqProducesNothingRatherThanAnEmptyShell(): void
    {
        // An FAQPage with no questions is markup that claims a section the page does not have.
        self::assertSame([], StructuredData::faq([]));
        self::assertSame('', StructuredData::script(StructuredData::faq([])));
    }

    public function testBreadcrumbPositionsAreSequentialAfterSkippingBlanks(): void
    {
        $schema = StructuredData::breadcrumbs([
            ['name' => 'Home', 'url' => 'https://example.com/'],
            ['name' => '', 'url' => 'https://example.com/ignored'],
            ['name' => 'Products', 'url' => 'https://example.com/products'],
        ]);
        self::assertSame([1, 2], array_column($schema['itemListElement'], 'position'));
    }

    public function testJobPostingMapsEmploymentTypeAndOmitsUnknownOnes(): void
    {
        $schema = StructuredData::jobPosting([
            'title' => 'Research Associate', 'description' => 'Work.',
            'employment_type' => 'permanent', 'organisation' => 'Example Labs',
            'date_posted' => '2026-01-05',
        ]);
        self::assertSame('FULL_TIME', $schema['employmentType']);

        $unknown = StructuredData::jobPosting([
            'title' => 'Research Associate', 'employment_type' => 'gig',
        ]);
        self::assertArrayNotHasKey('employmentType', $unknown);
    }

    public function testAnUnreadableDateIsOmitted(): void
    {
        $schema = StructuredData::jobPosting(['title' => 'Role', 'date_posted' => 'last Tuesday']);
        self::assertArrayNotHasKey('datePosted', $schema);
    }

    public function testScriptTagCannotBeClosedEarlyByAValue(): void
    {
        $schema = StructuredData::product(['name' => 'Odd </script><script>alert(1)</script> product']);
        $html = StructuredData::script($schema);

        // Without JSON_HEX_TAG the value closes the tag and the rest of the JSON becomes
        // markup the browser executes.
        self::assertStringNotContainsString('</script><script>', $html);
        self::assertSame(1, substr_count($html, '</script>'));
    }

    public function testScriptTagHoldsValidJson(): void
    {
        $html = StructuredData::script(StructuredData::organisation([
            'name' => 'Example Labs', 'url' => 'https://example.com',
        ]));
        preg_match('#<script type="application/ld\+json">(.*)</script>#s', $html, $m);
        self::assertNotEmpty($m);
        self::assertIsArrayJson($m[1]);
    }

    private static function assertIsArrayJson(string $json): void
    {
        $decoded = json_decode($json, true);
        self::assertTrue(is_array($decoded), 'the script body must be valid JSON');
    }

    public function testHtmlInTextIsStripped(): void
    {
        $schema = StructuredData::organisation(['name' => '<b>Example</b> Labs']);
        self::assertSame('Example Labs', $schema['name']);
    }
}

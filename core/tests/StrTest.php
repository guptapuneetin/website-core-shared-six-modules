<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Core\Support\Str;

final class StrTest extends BaseTestCase
{
    public function testSlug(): void
    {
        self::assertSame('anti-cd3-monoclonal-antibody', Str::slug('Anti-CD3 Monoclonal Antibody'));
        self::assertSame('a-b', Str::slug('  a   &   b  '));
        self::assertSame('item', Str::slug('!!!'), 'never empty, or the URL breaks');
    }

    public function testSlugTransliteratesWhenIntlIsAvailable(): void
    {
        if (!function_exists('transliterator_transliterate')) {
            self::markTestSkipped('intl not installed');
        }
        self::assertSame('cafe-creme', Str::slug('Café Crème'));
    }

    public function testLongSlugIsCutOnAWordBoundaryAndStamped(): void
    {
        $slug = Str::slug(str_repeat('reagent ', 30), 40);
        self::assertLessThanOrEqual(47, strlen($slug));
        self::assertDoesNotMatchRegularExpression('/-$/', $slug);
    }

    public function testTwoLongNamesSharingAPrefixDoNotCollapseOntoOneSlug(): void
    {
        $a = Str::slug(str_repeat('buffer ', 20) . 'alpha', 40);
        $b = Str::slug(str_repeat('buffer ', 20) . 'beta', 40);
        self::assertNotSame($a, $b);
    }

    public function testExcerptCutsOnAWordBoundary(): void
    {
        $text = 'A reagent for research use only, supplied lyophilised in a sealed vial.';
        $out = Str::excerpt($text, 30);
        self::assertStringEndsWith('…', $out);
        self::assertLessThanOrEqual(31, mb_strlen($out));
        self::assertStringNotContainsString('  ', $out);
    }

    public function testExcerptLeavesShortTextAlone(): void
    {
        self::assertSame('Short enough.', Str::excerpt('Short enough.', 100));
    }

    public function testExcerptStripsTags(): void
    {
        self::assertSame('bold text', Str::excerpt('<b>bold</b> text'));
    }

    public function testEscape(): void
    {
        self::assertSame('&lt;b&gt;', Str::e('<b>'));
        self::assertSame('', Str::e(null));
    }
}

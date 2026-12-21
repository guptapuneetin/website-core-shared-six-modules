<?php

declare(strict_types=1);

namespace PHPUnit\Framework;

/**
 * A minimal stand-in for PHPUnit's TestCase, loaded only when PHPUnit is absent.
 *
 * Why this exists: these modules deploy to shared hosts that often have PHP but no
 * Composer, and a test suite that cannot be run on the server it is deployed to does not
 * get run. The shim implements the small assertion surface the suite actually uses, so
 * `php tests/run.php` works anywhere PHP does, while `vendor/bin/phpunit` still runs the
 * identical test files wherever Composer is available.
 *
 * It is not a PHPUnit replacement and should not grow into one. If a test needs something
 * this lacks, add it here deliberately rather than reaching for a mocking framework.
 */
class AssertionFailed extends \RuntimeException
{
}

class SkippedTest extends \RuntimeException
{
}

abstract class TestCase
{
    public static int $assertions = 0;

    /** @var class-string<\Throwable>|null */
    private ?string $expectedException = null;

    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    /** @param class-string<\Throwable> $class */
    public function expectException(string $class): void
    {
        $this->expectedException = $class;
    }

    /** @return class-string<\Throwable>|null */
    public function expectedException(): ?string
    {
        return $this->expectedException;
    }

    public function runSetUp(): void
    {
        $this->setUp();
    }

    public function runTearDown(): void
    {
        $this->tearDown();
    }

    private static function pass(): void
    {
        self::$assertions++;
    }

    private static function fail_(string $message, string $note): never
    {
        throw new AssertionFailed(rtrim($message . ($note !== '' ? ' — ' . $note : '')));
    }

    public static function fail(string $message = 'Failed'): never
    {
        throw new AssertionFailed($message);
    }

    public static function markTestSkipped(string $message = ''): never
    {
        throw new SkippedTest($message);
    }

    public static function assertSame(mixed $expected, mixed $actual, string $note = ''): void
    {
        if ($expected !== $actual) {
            self::fail_(sprintf('Expected %s, got %s', self::show($expected), self::show($actual)), $note);
        }
        self::pass();
    }

    public static function assertNotSame(mixed $expected, mixed $actual, string $note = ''): void
    {
        if ($expected === $actual) {
            self::fail_(sprintf('Expected a value other than %s', self::show($expected)), $note);
        }
        self::pass();
    }

    public static function assertTrue(mixed $value, string $note = ''): void
    {
        if ($value !== true) {
            self::fail_('Expected true, got ' . self::show($value), $note);
        }
        self::pass();
    }

    public static function assertFalse(mixed $value, string $note = ''): void
    {
        if ($value !== false) {
            self::fail_('Expected false, got ' . self::show($value), $note);
        }
        self::pass();
    }

    public static function assertNull(mixed $value, string $note = ''): void
    {
        if ($value !== null) {
            self::fail_('Expected null, got ' . self::show($value), $note);
        }
        self::pass();
    }

    public static function assertNotNull(mixed $value, string $note = ''): void
    {
        if ($value === null) {
            self::fail_('Expected a value, got null', $note);
        }
        self::pass();
    }

    public static function assertCount(int $expected, mixed $value, string $note = ''): void
    {
        $count = is_countable($value) ? count($value) : -1;
        if ($count !== $expected) {
            self::fail_("Expected {$expected} item(s), got {$count}", $note);
        }
        self::pass();
    }

    public static function assertGreaterThan(mixed $floor, mixed $actual, string $note = ''): void
    {
        if (!($actual > $floor)) {
            self::fail_(sprintf('Expected more than %s, got %s', self::show($floor), self::show($actual)), $note);
        }
        self::pass();
    }

    public static function assertGreaterThanOrEqual(mixed $floor, mixed $actual, string $note = ''): void
    {
        if (!($actual >= $floor)) {
            self::fail_(sprintf('Expected at least %s, got %s', self::show($floor), self::show($actual)), $note);
        }
        self::pass();
    }

    public static function assertLessThanOrEqual(mixed $ceiling, mixed $actual, string $note = ''): void
    {
        if (!($actual <= $ceiling)) {
            self::fail_(sprintf('Expected at most %s, got %s', self::show($ceiling), self::show($actual)), $note);
        }
        self::pass();
    }

    public static function assertStringContainsString(string $needle, string $haystack, string $note = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            self::fail_(sprintf('Expected %s to contain %s', self::show($haystack), self::show($needle)), $note);
        }
        self::pass();
    }

    public static function assertStringNotContainsString(string $needle, string $haystack, string $note = ''): void
    {
        if (str_contains($haystack, $needle)) {
            self::fail_(sprintf('Expected %s not to contain %s', self::show($haystack), self::show($needle)), $note);
        }
        self::pass();
    }

    public static function assertStringStartsWith(string $prefix, string $value, string $note = ''): void
    {
        if (!str_starts_with($value, $prefix)) {
            self::fail_(sprintf('Expected %s to start with %s', self::show($value), self::show($prefix)), $note);
        }
        self::pass();
    }

    public static function assertStringEndsWith(string $suffix, string $value, string $note = ''): void
    {
        if (!str_ends_with($value, $suffix)) {
            self::fail_(sprintf('Expected %s to end with %s', self::show($value), self::show($suffix)), $note);
        }
        self::pass();
    }

    public static function assertMatchesRegularExpression(string $pattern, string $value, string $note = ''): void
    {
        if (!preg_match($pattern, $value)) {
            self::fail_(sprintf('Expected %s to match %s', self::show($value), $pattern), $note);
        }
        self::pass();
    }

    public static function assertDoesNotMatchRegularExpression(string $pattern, string $value, string $note = ''): void
    {
        if (preg_match($pattern, $value)) {
            self::fail_(sprintf('Expected %s not to match %s', self::show($value), $pattern), $note);
        }
        self::pass();
    }

    public static function assertNotFalse(mixed $value, string $note = ''): void
    {
        if ($value === false) {
            self::fail_('Expected anything but false', $note);
        }
        self::pass();
    }

    public static function assertNotEmpty(mixed $value, string $note = ''): void
    {
        if (empty($value)) {
            self::fail_('Expected a non-empty value, got ' . self::show($value), $note);
        }
        self::pass();
    }

    public static function assertIsArray(mixed $value, string $note = ''): void
    {
        if (!is_array($value)) {
            self::fail_('Expected an array, got ' . get_debug_type($value), $note);
        }
        self::pass();
    }

    /** @param array<array-key,mixed> $haystack */
    public static function assertContains(mixed $needle, array $haystack, string $note = ''): void
    {
        if (!in_array($needle, $haystack, true)) {
            self::fail_('Expected the array to contain ' . self::show($needle), $note);
        }
        self::pass();
    }

    /** @param array<array-key,mixed> $haystack */
    public static function assertNotContains(mixed $needle, array $haystack, string $note = ''): void
    {
        if (in_array($needle, $haystack, true)) {
            self::fail_('Expected the array not to contain ' . self::show($needle), $note);
        }
        self::pass();
    }

    /** @param array<array-key,mixed> $array */
    public static function assertArrayHasKey(string|int $key, array $array, string $note = ''): void
    {
        if (!array_key_exists($key, $array)) {
            self::fail_("Expected the array to have the key {$key}", $note);
        }
        self::pass();
    }

    /** @param array<array-key,mixed> $array */
    public static function assertArrayNotHasKey(string|int $key, array $array, string $note = ''): void
    {
        if (array_key_exists($key, $array)) {
            self::fail_("Expected the array not to have the key {$key}", $note);
        }
        self::pass();
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            is_string($value) => '"' . (mb_strlen($value) > 120 ? mb_substr($value, 0, 117) . '…' : $value) . '"',
            is_bool($value)   => $value ? 'true' : 'false',
            $value === null   => 'null',
            is_scalar($value) => (string)$value,
            is_array($value)  => 'array(' . count($value) . ')',
            default           => get_debug_type($value),
        };
    }
}

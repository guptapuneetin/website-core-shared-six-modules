<?php

declare(strict_types=1);

namespace Platform\Crm\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Platform\Crm\Money;

final class MoneyTest extends BaseTestCase
{
    public function testParsesWhatAPersonTypes(): void
    {
        self::assertSame(123450, Money::parse('1,234.50')->minor);
        self::assertSame(123450, Money::parse('₹1234.5')->minor);
        self::assertSame(123400, Money::parse('1234')->minor);
    }

    public function testRejectsSomethingThatIsNotAnAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::parse('on request');
    }

    public function testSummingLinesDoesNotDrift(): void
    {
        // The whole reason amounts are integers: 0.1 has no exact float representation, so
        // a hundred float lines of 10.10 do not sum to 1010.00.
        $total = Money::minor(0);
        for ($i = 0; $i < 100; $i++) {
            $total = $total->plus(Money::parse('10.10'));
        }
        self::assertSame('1,010.00', $total->decimal());
    }

    public function testTaxAtBasisPoints(): void
    {
        // 18% GST on 1,000.00
        self::assertSame(18000, Money::parse('1000')->taxAt(1800)->minor);
        // Rounded half-up at the minor unit, matching the printed figure.
        self::assertSame(19, Money::parse('1.05')->taxAt(1800)->minor);
    }

    public function testCombiningTwoCurrenciesIsRefused(): void
    {
        // Always a bug, never a conversion: there is no rate here.
        $this->expectException(InvalidArgumentException::class);
        Money::minor(100, 'INR')->plus(Money::minor(100, 'USD'));
    }

    public function testFormatting(): void
    {
        self::assertSame('₹1,234.50', Money::minor(123450)->format());
        self::assertSame('$10.00', Money::minor(1000, 'USD')->format());
        self::assertSame('AED 10.00', Money::minor(1000, 'AED')->format());
    }

    public function testNegativeAndZero(): void
    {
        self::assertTrue(Money::minor(0)->isZero());
        self::assertTrue(Money::parse('-5')->isNegative());
        self::assertSame(2000, Money::parse('10')->times(2)->minor);
    }
}

<?php

declare(strict_types=1);

namespace Platform\Crm;

use InvalidArgumentException;

/**
 * An amount of money, held as an integer number of minor units.
 *
 * Floating point cannot represent 0.1 exactly, so a total summed from float lines drifts,
 * and a client reconciling an invoice against a bank statement finds a penny missing with no
 * explanation. Every amount in this module is therefore an int of paise/cents, converted to
 * a decimal only for display.
 *
 * Tax rates are basis points (1% = 100) for the same reason: 18% GST as a float multiplied
 * across a hundred lines does not sum to the same figure twice.
 */
final class Money
{
    private function __construct(
        public readonly int $minor,
        public readonly string $currency,
    ) {
    }

    public static function minor(int $minor, string $currency = 'INR'): self
    {
        return new self($minor, strtoupper($currency));
    }

    /**
     * Parse a decimal amount as typed by a person: "1,234.50", "₹1234.5", "1234".
     *
     * Rounded half-up at the minor unit, which is what an invoice does; bankers' rounding
     * would be defensible but would not match the figure the customer sees on paper.
     */
    public static function parse(string $amount, string $currency = 'INR'): self
    {
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $amount));
        if ($clean === '' || $clean === null || !is_numeric($clean)) {
            throw new InvalidArgumentException("Not an amount: {$amount}");
        }

        return new self((int)round((float)$clean * 100), strtoupper($currency));
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function times(int $quantity): self
    {
        return new self($this->minor * $quantity, $this->currency);
    }

    /** Tax at a rate in basis points, rounded half-up to the minor unit. */
    public function taxAt(int $basisPoints): self
    {
        return new self((int)round($this->minor * $basisPoints / 10000), $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    /** "1,234.50" — digits only, so a template can place the symbol itself. */
    public function decimal(): string
    {
        return number_format($this->minor / 100, 2, '.', ',');
    }

    public function format(): string
    {
        $symbol = match ($this->currency) {
            'INR' => '₹',
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            default => $this->currency . ' ',
        };

        return $symbol . $this->decimal();
    }

    private function assertSameCurrency(self $other): void
    {
        if ($other->currency !== $this->currency) {
            // Adding two currencies is always a bug, never a conversion: there is no rate here.
            throw new InvalidArgumentException("Cannot combine {$this->currency} with {$other->currency}.");
        }
    }
}

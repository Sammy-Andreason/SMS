<?php

declare(strict_types=1);

namespace App\Platform\Money;

use InvalidArgumentException;
use OverflowException;

/**
 * An amount of money in chhetrum (1 Nu. = 100 chhetrum), the unit every money column stores (ARCHITECTURE 3.2).
 * Integer arithmetic only: anything that could pass PHP_INT_MAX is worked in bcmath strings and refused with an
 * OverflowException when the result does not fit, because PHP would silently turn it into a float. A Money may be
 * negative (chhetrum(), minusAllowingNegative(), times() by a negative); minus() refuses a negative result. A money
 * column cannot store one: its sign CHECK is the backstop, and the sign is carried by a kind or a side column.
 */
final readonly class Money
{
    public const int CHHETRUM_PER_NGULTRUM = 100;

    /** What a person types: whole ngultrum, plain or grouped by thousands or by lakh, and up to two decimals. */
    private const string TYPED = '/^(?<whole>\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.(?<fraction>\d{1,2}))?$/D';

    /** A rate as numeric(9,6) stores it: a plain decimal, at most three whole digits and six places. */
    private const string RATE = '/^\d{1,3}(?:\.\d{1,6})?$/D';

    private function __construct(public int $chhetrum) {}

    public static function chhetrum(int $chhetrum): self
    {
        return new self($chhetrum);
    }

    public static function ngultrum(int $ngultrum): self
    {
        return new self(self::exact(bcmul((string) $ngultrum, (string) self::CHHETRUM_PER_NGULTRUM)));
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * Typed ngultrum: `14000`, `14,000`, `1,40,000` or `14000.50`. Surrounding spaces are ignored and leading zeros
     * accepted (`014000` is 14,000). Refuses blank text, any other whitespace or control character (a form trims
     * surrounding whitespace before it parses), letters, a sign, more than two decimals, loose commas and an amount
     * too large to hold.
     */
    public static function parse(string $typed): self
    {
        if (preg_match(self::TYPED, trim($typed, ' '), $parts) !== 1) {
            throw InvalidAmount::typed();
        }

        // Whole ngultrum then two chhetrum digits: the amount in chhetrum, as digits.
        $digits = str_replace(',', '', $parts['whole']).str_pad($parts['fraction'] ?? '', 2, '0');

        if (! is_numeric($digits)) {
            throw InvalidAmount::typed();
        }

        try {
            return new self(self::exact(bcadd($digits, '0')));
        } catch (OverflowException) {
            throw InvalidAmount::typed();
        }
    }

    /**
     * @param  iterable<self>  $amounts
     */
    public static function sum(iterable $amounts): self
    {
        $total = '0';

        foreach ($amounts as $amount) {
            $total = bcadd($total, (string) $amount->chhetrum);
        }

        return new self(self::exact($total));
    }

    public function plus(self $other): self
    {
        return new self(self::exact(bcadd((string) $this->chhetrum, (string) $other->chhetrum)));
    }

    /** Refuses a result below zero (InvalidAmount); minusAllowingNegative is for a balance that may go negative. */
    public function minus(self $other): self
    {
        $result = $this->minusAllowingNegative($other);

        return $result->chhetrum < 0 ? throw InvalidAmount::negative('A subtraction') : $result;
    }

    public function minusAllowingNegative(self $other): self
    {
        return new self(self::exact(bcsub((string) $this->chhetrum, (string) $other->chhetrum)));
    }

    public function times(int $factor): self
    {
        return new self(self::exact(bcmul((string) $this->chhetrum, (string) $factor)));
    }

    /**
     * This amount times $rate, a decimal string as numeric(9,6) gives it (`'0.250000'` is a quarter), rounded once
     * from the exact product. Rates are data, never a float.
     */
    public function percentage(string $rate, RoundingMode $mode): self
    {
        if (! is_numeric($rate) || preg_match(self::RATE, $rate) !== 1) {
            throw new InvalidArgumentException('A rate is a decimal of at most six places, not negative.');
        }

        return self::rounded(bcmul((string) $this->chhetrum, $rate, 6), $mode);
    }

    public function roundTo(RoundingMode $mode): self
    {
        return self::rounded((string) $this->chhetrum, $mode);
    }

    public function isZero(): bool
    {
        return $this->chhetrum === 0;
    }

    public function isPositive(): bool
    {
        return $this->chhetrum > 0;
    }

    /** -1, 0 or 1 as this amount is less than, equal to or more than $other. */
    public function compare(self $other): int
    {
        return $this->chhetrum <=> $other->chhetrum;
    }

    public function equals(self $other): bool
    {
        return $this->chhetrum === $other->chhetrum;
    }

    public function min(self $other): self
    {
        return $other->chhetrum < $this->chhetrum ? $other : $this;
    }

    public function max(self $other): self
    {
        return $other->chhetrum > $this->chhetrum ? $other : $this;
    }

    /**
     * Splits this amount in proportion to $weights, one part per weight. Each part is its share rounded down; the
     * chhetrum left over go one each to the first parts with a weight, so the parts always add up to the whole.
     *
     * @param  list<int>  $weights  none negative, at least one above zero
     * @return list<self>
     */
    public function allocate(array $weights): array
    {
        if ($this->chhetrum < 0) {
            throw InvalidAmount::negative('An allocation');
        }

        $total = '0';
        foreach ($weights as $weight) {
            $total = $weight >= 0 ? bcadd($total, (string) $weight) : throw new InvalidArgumentException('A weight cannot be negative.');
        }

        if (bccomp($total, '0') !== 1) {
            throw new InvalidArgumentException('Allocating needs at least one weight above zero.');
        }

        $parts = [];
        $left = $this->chhetrum;
        foreach ($weights as $weight) {
            $part = self::exact(bcdiv(bcmul((string) $this->chhetrum, (string) $weight), $total, 0));
            $parts[] = $part;
            $left -= $part;
        }

        // Fewer chhetrum are left than there are parts with a weight (each lost less than one), so one pass is enough.
        foreach ($weights as $index => $weight) {
            if ($left > 0 && $weight > 0) {
                $parts[$index]++;
                $left--;
            }
        }

        return array_values(array_map(fn (int $part): self => new self($part), $parts));
    }

    /** `Nu. 14,000.00`, as screens and documents show it; `-Nu. 50.00` below zero. */
    public function format(): string
    {
        [$sign, $whole, $fraction] = $this->parts();
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));

        return "{$sign}Nu. {$grouped}.{$fraction}";
    }

    /**
     * `14000.00`: no symbol and no grouping, for a spreadsheet cell. Money::parse reads a non-negative one back;
     * parse refuses a sign, so `-14000.00` does not.
     */
    public function formatPlain(): string
    {
        [$sign, $whole, $fraction] = $this->parts();

        return "{$sign}{$whole}.{$fraction}";
    }

    /**
     * The sign ('' or '-'), the whole ngultrum and the two chhetrum digits, worked on the digits as text (the
     * absolute value of PHP_INT_MIN is not an int).
     *
     * @return array{string, string, string}
     */
    private function parts(): array
    {
        $digits = str_pad(ltrim((string) $this->chhetrum, '-'), 3, '0', STR_PAD_LEFT);

        return [$this->chhetrum < 0 ? '-' : '', substr($digits, 0, -2), substr($digits, -2)];
    }

    /**
     * $chhetrum (an exact decimal string) as a whole number of the mode's unit.
     *
     * @param  numeric-string  $chhetrum
     */
    private static function rounded(string $chhetrum, RoundingMode $mode): self
    {
        $unit = (string) $mode->unit();
        $units = bcdiv($chhetrum, $unit, 8);

        if ($mode->halfUp()) {
            $units = bcadd($units, str_starts_with($units, '-') ? '-0.5' : '0.5', 8);
        }

        // Scale 0 truncates toward zero.
        return new self(self::exact(bcmul(bcadd($units, '0', 0), $unit, 0)));
    }

    /**
     * An integer decimal string as an int, or an OverflowException when it does not fit in one.
     *
     * @param  numeric-string  $integer
     */
    private static function exact(string $integer): int
    {
        if (bccomp($integer, (string) PHP_INT_MAX) === 1 || bccomp($integer, (string) PHP_INT_MIN) === -1) {
            throw new OverflowException('The amount is too large to hold.');
        }

        return (int) $integer;
    }
}

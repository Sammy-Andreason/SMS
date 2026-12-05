<?php

declare(strict_types=1);

namespace App\Platform\Money;

use InvalidArgumentException;
use OverflowException;

/**
 * An amount of money in chhetrum (1 Nu. = 100 chhetrum), the unit every money column stores (ARCHITECTURE 3.2).
 * Integer arithmetic only. PHP turns an int result past PHP_INT_MAX into a float without a word, so every native
 * result is checked to still be an int and an OverflowException is thrown when it is not; what cannot be done in
 * ints (a typed amount, a rate, a weighted share) is worked in bcmath strings. A Money may be negative (chhetrum(),
 * minusAllowingNegative(), times() by a negative); minus() refuses a negative result. A money column cannot store
 * one: its sign CHECK is the backstop, and the sign is carried by a kind or a side column.
 */
final readonly class Money
{
    public const int CHHETRUM_PER_NGULTRUM = 100;

    /** The currency label screens, documents and the money field show. */
    public const string SYMBOL = 'Nu.';

    /** What a person types: whole ngultrum, plain or grouped by thousands or by lakh, and up to two decimals. */
    private const string TYPED = '/^(?<whole>\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.(?<fraction>\d{1,2}))?$/D';

    /** A rate as numeric(9,6) stores it: a plain decimal, at most three whole digits and six places. */
    private const string RATE = '/^\d{1,3}(?:\.\d{1,6})?$/D';

    /** A rate taken off (percentageOff): from 0 to 1, at most six places. */
    private const string RATE_OFF = '/^(?:0(?:\.\d{1,6})?|1(?:\.0{1,6})?)$/D';

    /** PHP_INT_MAX and PHP_INT_MIN as bcmath compares them. */
    private const string INT_MAX = '9223372036854775807';

    private const string INT_MIN = '-9223372036854775808';

    private function __construct(public int $chhetrum) {}

    public static function chhetrum(int $chhetrum): self
    {
        return new self($chhetrum);
    }

    public static function ngultrum(int $ngultrum): self
    {
        return new self(self::checked($ngultrum * self::CHHETRUM_PER_NGULTRUM));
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

        // Whole ngultrum then two chhetrum digits: the amount in chhetrum, as digits (the pattern allows nothing else).
        /** @var numeric-string $digits */
        $digits = str_replace(',', '', $parts['whole']).str_pad($parts['fraction'] ?? '', 2, '0');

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
        $total = 0;

        foreach ($amounts as $amount) {
            // A float from the first overflow on, so one check at the end is enough. Fail-safe: an overflow part-way
            // is refused even if later negative amounts would bring the total back within range.
            $total += $amount->chhetrum;
        }

        return new self(self::checked($total));
    }

    public function plus(self $other): self
    {
        return new self(self::checked($this->chhetrum + $other->chhetrum));
    }

    /** Refuses a result below zero (InvalidAmount); minusAllowingNegative is for a balance that may go negative. */
    public function minus(self $other): self
    {
        $result = $this->minusAllowingNegative($other);

        return $result->chhetrum < 0 ? throw InvalidAmount::negative('A subtraction') : $result;
    }

    public function minusAllowingNegative(self $other): self
    {
        return new self(self::checked($this->chhetrum - $other->chhetrum));
    }

    /** The amount without its sign: a balance's size, whichever way it stands. */
    public function abs(): self
    {
        return $this->chhetrum < 0 ? new self(self::checked(-$this->chhetrum)) : $this;
    }

    public function times(int $factor): self
    {
        return new self(self::checked($this->chhetrum * $factor));
    }

    /**
     * This amount times $rate, a decimal string as numeric(9,6) gives it (`'0.250000'` is a quarter), rounded once
     * from the exact product. Rates are data, never a float.
     */
    public function percentage(string $rate, RoundingMode $mode): self
    {
        // is_numeric is implied by the pattern; PHPStan needs it to know the rate is a numeric-string.
        if (preg_match(self::RATE, $rate) !== 1 || ! is_numeric($rate)) {
            throw new InvalidArgumentException('A rate is a decimal of at most six places, not negative.');
        }

        // The three scales below are exact (an int times six places, divided by 1 or 100, plus a half). Any scale of
        // one place or more gives the same result, as truncating toward zero never crosses a half or a whole, which
        // is all the last step looks at; so a mutant moving one of them by one is equivalent, and is ignored. The
        // last step's scale 0 is not: a decimal string goes through a float in exact()'s int cast.
        $chhetrum = bcmul((string) $this->chhetrum, $rate, 6); // @pest-mutate-ignore: IncrementInteger,DecrementInteger
        $unit = (string) $mode->unit();
        $units = bcdiv($chhetrum, $unit, 8); // @pest-mutate-ignore: IncrementInteger,DecrementInteger

        if ($mode->halfUp()) { // a half away from zero, as roundTo
            $units = bcadd($units, str_starts_with($units, '-') ? '-0.5' : '0.5', 8); // @pest-mutate-ignore: IncrementInteger,DecrementInteger
        }

        // Scale 0 truncates toward zero.
        return new self(self::exact(bcmul(bcadd($units, '0', 0), $unit, 0)));
    }

    /**
     * What is left of this amount with $rate taken off (a discount: `'0.05'` off Nu. 100 leaves Nu. 95), rounded
     * once from the exact product, so the rest is rounded, never the part taken off. $rate is from 0 to 1, of at
     * most six places (numeric(9,6)).
     */
    public function percentageOff(string $rate, RoundingMode $mode): self
    {
        if (preg_match(self::RATE_OFF, $rate) !== 1 || ! is_numeric($rate)) {
            throw new InvalidArgumentException('A rate off is a decimal from 0 to 1, of at most six places.');
        }

        // 1 - rate is exact at six places, the most a rate has.
        return $this->percentage(bcsub('1', $rate, 6), $mode);
    }

    /** Half-up rounds an exact half away from zero; down rounds toward zero. */
    public function roundTo(RoundingMode $mode): self
    {
        $unit = $mode->unit();
        $whole = intdiv($this->chhetrum, $unit);
        $rest = $this->chhetrum % $unit;

        if ($mode->halfUp()) {
            // The rest is under one unit, so this is 1 (or -1 below zero) exactly when it is at least half of one.
            $whole += intdiv($rest * 2, $unit);
        }

        return new self(self::checked($whole * $unit));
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
        return new self(min($this->chhetrum, $other->chhetrum));
    }

    public function max(self $other): self
    {
        return new self(max($this->chhetrum, $other->chhetrum));
    }

    /**
     * Splits this amount in proportion to $weights, one part per weight. Each part is its share rounded down; the
     * chhetrum left over go one each to the first parts with a weight, so the parts always add up to the whole.
     * Shares are worked in ints, and in bcmath only when a product or the total of the weights would overflow.
     *
     * @param  list<int>  $weights  none negative, at least one above zero
     * @return list<self>
     */
    public function allocate(array $weights): array
    {
        if ($this->chhetrum < 0) {
            throw InvalidAmount::negative('An allocation');
        }

        if ($weights === []) {
            throw new InvalidArgumentException('Allocating needs at least one weight.');
        }

        $total = 0;
        foreach ($weights as $weight) {
            $total += $weight >= 0 ? $weight : throw new InvalidArgumentException('A weight cannot be negative.');
        }

        if ($total === 0) { // past PHP_INT_MAX the total is a float, and so not zero
            throw new InvalidArgumentException('Allocating needs at least one weight above zero.');
        }

        $nativeTotal = self::intOrNull($total);
        $amount = (string) $this->chhetrum;
        $bcTotal = $nativeTotal === null ? self::bcSum($weights) : (string) $nativeTotal;

        $parts = [];
        $left = $this->chhetrum;
        foreach ($weights as $weight) {
            $product = self::intOrNull($this->chhetrum * $weight);
            $part = $product !== null && $nativeTotal !== null
                ? intdiv($product, $nativeTotal)
                : self::exact(bcdiv(bcmul($amount, (string) $weight), $bcTotal, 0));
            $parts[] = $part;
            $left -= $part;
        }

        // Fewer chhetrum are left than there are parts with a weight (each lost less than one), so one pass is enough.
        $allocated = [];
        foreach ($parts as $index => $part) {
            $extra = $left > 0 && $weights[$index] > 0 ? 1 : 0;
            $left -= $extra;
            $allocated[] = new self($part + $extra);
        }

        return $allocated;
    }

    /** `Nu. 14,000.00`, as screens and documents show it; `-Nu. 50.00` below zero. */
    public function format(): string
    {
        [$sign, $whole, $fraction] = $this->parts();

        return $sign.self::SYMBOL.' '.self::grouped($whole).".{$fraction}";
    }

    /**
     * `14,000`, or `14,000.50` with chhetrum: grouped, no symbol, and the chhetrum only when there are some; for a
     * short text such as an SMS (C13). `-14,000` below zero.
     */
    public function formatShort(): string
    {
        [$sign, $whole, $fraction] = $this->parts();

        return $sign.self::grouped($whole).($fraction === '00' ? '' : ".{$fraction}");
    }

    /** `14000` as `14,000`: the whole ngultrum in threes. */
    private static function grouped(string $whole): string
    {
        return strrev(implode(',', str_split(strrev($whole), 3)));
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
     * The sign ('' or '-'), the whole ngultrum and the two chhetrum digits.
     *
     * @return array{string, string, string}
     */
    private function parts(): array
    {
        $sign = $this->chhetrum < 0 ? '-' : '';

        if ($this->chhetrum === PHP_INT_MIN) { // its absolute value is not an int: split its digits as text
            return [$sign, substr(self::INT_MIN, 1, -2), substr(self::INT_MIN, -2)];
        }

        $absolute = abs($this->chhetrum);

        return [
            $sign,
            (string) intdiv($absolute, self::CHHETRUM_PER_NGULTRUM),
            str_pad((string) ($absolute % self::CHHETRUM_PER_NGULTRUM), 2, '0', STR_PAD_LEFT),
        ];
    }

    /** A native result as an int, or an OverflowException when PHP made it a float. */
    private static function checked(mixed $result): int
    {
        return self::intOrNull($result) ?? throw new OverflowException('The amount is too large to hold.');
    }

    private static function intOrNull(mixed $result): ?int
    {
        return is_int($result) ? $result : null;
    }

    /**
     * @param  list<int>  $values
     * @return numeric-string
     */
    private static function bcSum(array $values): string
    {
        $total = '0';
        foreach ($values as $value) {
            $total = bcadd($total, (string) $value);
        }

        return $total;
    }

    /**
     * An integer decimal string (as bcmath writes it) as an int, or an OverflowException when it does not fit.
     *
     * @param  numeric-string  $integer
     */
    private static function exact(string $integer): int
    {
        if (bccomp($integer, self::INT_MAX) === 1 || bccomp($integer, self::INT_MIN) === -1) {
            throw new OverflowException('The amount is too large to hold.');
        }

        return (int) $integer;
    }
}

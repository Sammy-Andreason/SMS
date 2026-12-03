<?php

declare(strict_types=1);

namespace App\Platform\Numbering;

use InvalidArgumentException;

/**
 * A document number from its pattern (D28): `RCT-{FY}-{000000}` with FY 2027 and 123 is `RCT-2027-000123`.
 *
 * `{000000}`, one run of zeros in braces, is the number padded to that width (a wider number is printed whole).
 * Any other `{NAME}` is replaced by $tokens['NAME'], such as the financial year's `FY`. A pattern with no zero run or
 * two, a token not given, a brace left over, or a number below 1 is a programming error: a receipt number is never
 * printed half-made.
 */
final class NumberFormat
{
    /**
     * The validation rule of a number pattern setting (`ledger.journal.format`, `fees.receipt.format`, ...): it
     * passes exactly the patterns apply() can apply with $tokens given (one zero run, no other token, no stray
     * brace), so one bad save can never stop every document of a school. A `regex:` rule, so a manifest's string
     * rules can hold it; put it in the rules array, never in a `|` list.
     */
    public static function rule(string ...$tokens): string
    {
        $text = '[^{}]*';
        $named = $tokens === [] ? '' : '(?:\\{(?:'.implode('|', array_map(fn (string $token): string => preg_quote($token, '/'), $tokens)).')\\}'.$text.')*';

        return 'regex:/^'.$text.$named.'\\{0+\\}'.$text.$named.'\\z/u';
    }

    /** @param  array<string, string>  $tokens */
    public static function apply(string $pattern, int $number, array $tokens): string
    {
        if ($number < 1) {
            throw new InvalidArgumentException("A document number starts at 1; [{$number}] was given.");
        }

        $zeroRuns = 0;
        $formatted = preg_replace_callback('/\{([^{}]+)\}/', function (array $match) use ($pattern, $number, $tokens, &$zeroRuns): string {
            $name = $match[1];

            if (preg_match('/^0+$/', $name) === 1) {
                $zeroRuns++;

                return str_pad((string) $number, strlen($name), '0', STR_PAD_LEFT);
            }

            return $tokens[$name] ?? throw new InvalidArgumentException("The number pattern [{$pattern}] uses {{$name}}, which was not given.");
        }, $pattern);

        if ($formatted === null) {
            throw new InvalidArgumentException("The number pattern [{$pattern}] could not be read.");
        }

        if ($zeroRuns !== 1) {
            throw new InvalidArgumentException("The number pattern [{$pattern}] needs exactly one zero run such as {000000}.");
        }

        if (strpbrk($formatted, '{}') !== false) {
            throw new InvalidArgumentException("The number pattern [{$pattern}] has a brace that is not a token.");
        }

        return $formatted;
    }

    /**
     * A PostgreSQL regular expression that a number made by apply($pattern, n, $tokens) matches whole, its one group
     * being n's digits (C14: the receipt register reads each number's place from its text). The tokens are given
     * literally, so a number of another scope does not match; a number made in another pattern does not either.
     *
     * @param  array<string, string>  $tokens
     */
    public static function sequencePattern(string $pattern, array $tokens): string
    {
        $parts = preg_split('/(\{[^{}]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            throw new InvalidArgumentException("The number pattern [{$pattern}] could not be read.");
        }

        $regex = '';
        foreach ($parts as $part) {
            $name = preg_match('/^\{([^{}]+)\}$/', $part, $match) === 1 ? $match[1] : null;
            $regex .= match (true) {
                $name === null => self::literal($part),
                preg_match('/^0+$/', $name) === 1 => '([0-9]+)',
                default => self::literal($tokens[$name] ?? throw new InvalidArgumentException("The number pattern [{$pattern}] uses {{$name}}, which was not given.")),
            };
        }

        return '^'.$regex.'$';
    }

    /** $text with every character a PostgreSQL regular expression gives a meaning escaped. */
    private static function literal(string $text): string
    {
        return (string) preg_replace_callback('/[\\\\.^$|?*+()\\[\\]{}\\-]/', fn (array $match): string => '\\'.$match[0], $text);
    }
}

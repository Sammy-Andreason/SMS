<?php

declare(strict_types=1);

namespace App\Platform\Money;

/**
 * An amount in words, as a receipt prints it beside the figures (D29): `Ngultrum fourteen thousand only`, and
 * `... and fifty chhetrum only` when there are chhetrum. Short scale (thousand, million, billion), the same
 * grouping Money::format shows.
 */
final class AmountInWords
{
    private const array ONES = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
        'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    private const array TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    private const array SCALES = ['', 'thousand', 'million', 'billion', 'trillion', 'quadrillion'];

    public static function english(Money $amount): string
    {
        if ($amount->chhetrum < 0) {
            throw InvalidAmount::negative('An amount in words');
        }

        $ngultrum = intdiv($amount->chhetrum, Money::CHHETRUM_PER_NGULTRUM);
        $chhetrum = $amount->chhetrum % Money::CHHETRUM_PER_NGULTRUM;
        $words = 'Ngultrum '.self::number($ngultrum);

        return ($chhetrum === 0 ? $words : $words.' and '.self::number($chhetrum).' chhetrum').' only';
    }

    /** A whole number of at most PHP_INT_MAX / 100, not negative, in words. */
    private static function number(int $number): string
    {
        if ($number === 0) {
            return self::ONES[0];
        }

        $groups = [];
        foreach (self::SCALES as $scale) {
            $group = $number % 1000;
            $number = intdiv($number, 1000);

            if ($group > 0) {
                array_unshift($groups, trim(self::belowThousand($group).' '.$scale));
            }

            if ($number === 0) {
                break;
            }
        }

        return implode(' ', $groups);
    }

    /** 1 to 999: `one hundred sixty-eight`. */
    private static function belowThousand(int $number): string
    {
        $hundreds = intdiv($number, 100);
        $rest = $number % 100;
        $words = $hundreds > 0 ? [self::ONES[$hundreds].' hundred'] : [];

        if ($rest >= 20) {
            $words[] = self::TENS[intdiv($rest, 10)].($rest % 10 > 0 ? '-'.self::ONES[$rest % 10] : '');
        } elseif ($rest > 0) {
            $words[] = self::ONES[$rest];
        }

        return implode(' ', $words);
    }
}

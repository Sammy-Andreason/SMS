<?php

declare(strict_types=1);

namespace App\Platform\Support;

/**
 * The ending of an account number shown in clear beside the encrypted number (a supplier's bank account, and the
 * school's own bank accounts in Banking): at most its last four characters, and never more than half of it, so a short
 * number is never shown whole or nearly so (phase E review m3). Null when not even one character may be shown.
 */
final class LastDigits
{
    public const int MAX = 4;

    public static function of(string $number): ?string
    {
        $shown = min(self::MAX, intdiv(mb_strlen($number), 2));

        return $shown === 0 ? null : mb_substr($number, -$shown);
    }
}

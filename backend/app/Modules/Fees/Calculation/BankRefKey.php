<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use Illuminate\Support\Str;

/**
 * The key a bank journal number (or a cheque number) is compared by (design 5.2): what the clerk typed, trimmed,
 * upper-cased, with every space and dash taken out, so `ab 12-34` and `AB1234` are one number. The duplicate index
 * on fee_payments is over this key, per receiving account.
 */
final class BankRefKey
{
    public static function normalise(string $typed): string
    {
        return Str::of($typed)->replaceMatches('/[\s\p{Pd}]+/u', '')->upper()->toString();
    }
}

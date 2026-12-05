<?php

declare(strict_types=1);

namespace App\Platform\Support;

use Illuminate\Support\Str;

/**
 * The key a bank journal number, a transfer reference or a cheque number is compared by (design 5.2; plan M2, E3):
 * what was typed, trimmed, upper-cased, with every space and dash taken out, so `ft-12 345` and `FT12345` are one
 * number. Nothing left (nothing typed, or only spaces and dashes) is no key. The one rule: Fees' bank journal numbers
 * (Calculation\BankRefKey), Payables' bill payments and Banking's statement lines are all keyed by it, so a statement
 * line meets the document it pays by the same key.
 */
final class ReferenceKey
{
    public static function of(?string $text): ?string
    {
        $key = Str::of((string) $text)->replaceMatches('/[\s\p{Pd}]+/u', '')->upper()->toString();

        return $key === '' ? null : $key;
    }
}

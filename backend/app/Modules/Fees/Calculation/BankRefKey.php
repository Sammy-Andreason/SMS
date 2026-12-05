<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Support\ReferenceKey;

/**
 * The key a bank journal number (or a cheque number) is compared by (design 5.2): what the clerk typed, trimmed,
 * upper-cased, with every space and dash taken out, so `ab 12-34` and `AB1234` are one number. The duplicate index
 * on fee_payments is over this key, per receiving account. The rule itself is Platform\Support\ReferenceKey (plan M2,
 * E3), so a bill payment and a statement line are keyed alike; nothing left is the empty key here, as before.
 */
final class BankRefKey
{
    public static function normalise(string $typed): string
    {
        return ReferenceKey::of($typed) ?? '';
    }
}

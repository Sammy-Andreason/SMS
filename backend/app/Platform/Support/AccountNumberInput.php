<?php

declare(strict_types=1);

namespace App\Platform\Support;

use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/**
 * A bank account number as a form sends it, when the number held is never shown (a supplier's, Payables; the school's
 * own banks, Banking): a blank number keeps the one held, a tick removes it, both at once is refused (two answers to
 * one question), and a new number is kept with its ending in clear beside it (LastDigits). The one place that decides
 * it; each module keeps its own column names and refusal keys.
 */
final class AccountNumberInput
{
    /** The longest account number taken. */
    public const int MAX = 50;

    /**
     * The attribute changes for $input's `$numberKey` and `$clearKey`, written to `$column` and `$lastDigitsColumn`: none
     * when the number is blank and the tick not set. Refused with $tooLong (a number longer than MAX), $clearInvalid (a
     * tick that is not a yes or no) and $clearWithNumber (a new number with the tick).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     *
     * @throws FieldError
     */
    public static function attributes(array $input, string $numberKey, string $clearKey, string $column, string $lastDigitsColumn, FieldError $tooLong, FieldError $clearInvalid, FieldError $clearWithNumber): array
    {
        $clear = array_key_exists($clearKey, $input) && FieldInput::bool($input[$clearKey], $clearInvalid);
        $number = FieldInput::text($input[$numberKey] ?? null, $tooLong, self::MAX);
        if ($clear && $number !== null) {
            throw $clearWithNumber;
        }

        return match (true) {
            $clear => [$column => null, $lastDigitsColumn => null],
            $number !== null => [$column => $number, $lastDigitsColumn => LastDigits::of($number)],
            default => [],
        };
    }
}

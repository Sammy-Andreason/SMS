<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Platform\Money\Money;
use InvalidArgumentException;

/**
 * A yearly budget line spread over the year's $months months (its periods, so a short first year too) (design 3.13; D49): the same amount each month, in whole chhetrum,
 * and what is left over in the last month, so the months add up to the year. A figure below nothing (a deduction)
 * spreads the same way, below nothing. Pure.
 */
final class BudgetSpread
{
    /** @return list<Money> */
    public static function monthly(Money $yearly, int $months): array
    {
        if ($months < 1) {
            throw new InvalidArgumentException('A year is spread over one month or more.');
        }
        if ($yearly->compare(Money::zero()) < 0) {
            return array_map(fn (Money $month): Money => Money::zero()->minusAllowingNegative($month), self::monthly($yearly->abs(), $months));
        }

        // An even split gives the leftover chhetrum to the first months; each month takes the smallest part instead,
        // the last what remains. Equivalent mutants marked, each on its own line so the marker covers it alone:
        // allocate reads equal ratios in order (any start key, and one equal weight as well as another; a weight of
        // nothing is refused), and spreading an array into a list renumbers its keys.
        $parts = $yearly->allocate(array_fill(
            0, // @pest-mutate-ignore: IncrementInteger,DecrementInteger
            $months,
            1, // @pest-mutate-ignore: IncrementInteger
        ));
        $each = $parts[$months - 1];

        return [
            ...array_fill(
                0, // @pest-mutate-ignore: IncrementInteger,DecrementInteger
                $months - 1,
                $each,
            ),
            $yearly->minus($each->times($months - 1)),
        ];
    }
}

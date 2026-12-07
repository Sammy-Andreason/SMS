<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Platform\Money\Money;

/**
 * The surplus the balance sheet works out (design 3.12; D47: no closing entries; plan G1). Pure. Income and expenditure
 * are their totals on their normal sides (a contra account such as 4100 already counted as a deduction); a deficit is
 * a negative surplus.
 */
final class AccumulatedSurplus
{
    /**
     * "Accumulated surplus": 3100's posted balance (the old books' surplus, carried in only by the opening journal,
     * fees plan N11) plus every earlier financial year's income less expenditure.
     */
    public static function asOf(Money $postedOn3100, Money $incomeBeforeYear, Money $expenseBeforeYear): Money
    {
        return $postedOn3100->plus(self::forYear($incomeBeforeYear, $expenseBeforeYear));
    }

    /** "Surplus for the year to date", or for any range: income less expenditure. */
    public static function forYear(Money $income, Money $expense): Money
    {
        return $income->minusAllowingNegative($expense);
    }
}

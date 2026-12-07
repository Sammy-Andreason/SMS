<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Actions\SaveBudget;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Money\Money;

/** Budgets for the ledger tests (G3), saved by whoever is signed in in the current school. */
final class Budgets
{
    /** The financial year that starts on $startsOn. */
    public static function year(string $startsOn = '2027-01-01'): FiscalYear
    {
        return FiscalYear::query()->where('starts_on', $startsOn)->firstOrFail();
    }

    /** The month (financial period) that starts on the first of $month (`2027-03`). */
    public static function month(string $month): FiscalPeriod
    {
        return FiscalPeriod::query()->where('starts_on', $month.'-01')->firstOrFail();
    }

    /**
     * The ids of the months of the year that starts on $startsOn, in order.
     *
     * @return list<string>
     */
    public static function monthIds(string $startsOn = '2027-01-01'): array
    {
        return array_values(self::year($startsOn)->periods()->orderBy('starts_on')->get()->map(fn (FiscalPeriod $month): string => $month->id)->all());
    }

    /**
     * A yearly line: Nu. $ngultrum for the year on the account with $code (below nothing: a deduction).
     *
     * @return array{account_id: string, fiscal_period_id: ?string, amount: Money}
     */
    public static function yearly(string $code, int $ngultrum): array
    {
        return ['account_id' => LedgerChart::account($code)->id, 'fiscal_period_id' => null, 'amount' => Money::ngultrum($ngultrum)];
    }

    /**
     * A monthly line: Nu. $ngultrum for $month (`2027-03`) on the account with $code.
     *
     * @return array{account_id: string, fiscal_period_id: ?string, amount: Money}
     */
    public static function monthly(string $code, string $month, int $ngultrum): array
    {
        return ['account_id' => LedgerChart::account($code)->id, 'fiscal_period_id' => self::month($month)->id, 'amount' => Money::ngultrum($ngultrum)];
    }

    /**
     * A budget for the year starting $startsOn with $lines (new, or $budget saved again).
     *
     * @param  list<array{account_id: string, fiscal_period_id: ?string, amount: Money}>  $lines
     */
    public static function save(array $lines, string $startsOn = '2027-01-01', string $name = 'Budget 2027', ?Budget $budget = null): Budget
    {
        return app(SaveBudget::class)->handle($budget, self::year($startsOn)->id, $name, $lines);
    }

    /** The usual budget: fees Nu. 1,200,000 and salaries Nu. 600,000 for the year, stationery by month. */
    public static function usual(string $name = 'Budget 2027'): Budget
    {
        return self::save([self::yearly('4010', 1_200_000), self::yearly('5010', 600_000), self::monthly('5120', '2027-01', 5_000), self::monthly('5120', '2027-02', 7_000)], name: $name);
    }

    /** The usual budget, submitted by whoever is signed in. */
    public static function submitted(string $name = 'Budget 2027'): Budget
    {
        return app(SubmitBudget::class)->handle(self::usual($name));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Platform\Http\FieldInput;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * What every ledger report shares (design 8.1): its key, its title (`ledger.reports.<name>.title`) and its
 * permission, ledger.report.view. Each reads only through Queries (no writes, no locks: ReportOutput reads rows() in
 * a read-only snapshot), and checks its params again, since they come from the screen's state.
 */
abstract class LedgerReport implements Report
{
    public const string PERMISSION = 'ledger.report.view';

    public const string KEY = '';

    /** The financial statements on the Ledger's Reports page (Livewire\Reports), in the order it lists them. */
    public const array STATEMENTS = [IncomeAndExpenditure::KEY, BalanceSheet::KEY, CashFlowStatement::KEY, BudgetAgainstActual::KEY];

    /** The params each statement reads (the screen's filters; nothing else is passed to an export). */
    public const array PARAMS = [
        IncomeAndExpenditure::KEY => ['from', 'to', 'compare'],
        BalanceSheet::KEY => ['as_of'],
        CashFlowStatement::KEY => ['from', 'to'],
        BudgetAgainstActual::KEY => ['year', 'month'],
    ];

    /**
     * $key's params (PARAMS) with every default filled in: `to` and `as_of` today, `from` the first of `to`'s month,
     * `compare` none, `year` the financial year today falls in and `month` one of its months (BudgetAgainstActual; both
     * empty before the books have a year); a value a report cannot read becomes its default. What the screen shows and an export is given,
     * so the audit names the period.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    public static function resolve(string $key, array $params): array
    {
        $to = self::to($params);
        $resolved = [];
        $year = in_array('year', self::PARAMS[$key] ?? [], true) ? BudgetAgainstActual::fiscalYear($params) : null;
        foreach (self::PARAMS[$key] ?? [] as $name) {
            $resolved[$name] = match ($name) {
                'from' => self::from($params, $to)->toDateString(),
                'to' => $to->toDateString(),
                'compare' => IncomeAndExpenditure::compare($params),
                'as_of' => self::asOf($params)->toDateString(),
                'year' => $year->id ?? '',
                'month' => $year === null ? '' : (BudgetAgainstActual::month($params, $year) ?? ''),
            };
        }

        return $resolved;
    }

    /**
     * The day of a statement as of a date ($params['as_of']): a date the report can read, else today.
     *
     * @param  array<string, mixed>  $params
     */
    public static function asOf(array $params): CarbonImmutable
    {
        return self::date($params['as_of'] ?? null) ?? app(SchoolClock::class)->today();
    }

    public function key(): string
    {
        return static::KEY;
    }

    public function title(): string
    {
        return 'ledger.reports.'.substr(static::KEY, strlen('ledger.')).'.title';
    }

    public function permission(): string
    {
        return self::PERMISSION;
    }

    /**
     * The last day of a range ($params['to']): a date the report can read, else today.
     *
     * @param  array<string, mixed>  $params
     */
    public static function to(array $params): CarbonImmutable
    {
        return self::date($params['to'] ?? null) ?? app(SchoolClock::class)->today();
    }

    /**
     * The first day of a range ($params['from']): a date the report can read that is not after $to, else the first
     * day of $to's month.
     *
     * @param  array<string, mixed>  $params
     */
    public static function from(array $params, CarbonImmutable $to): CarbonImmutable
    {
        $from = self::date($params['from'] ?? null);

        return $from !== null && $from->lessThanOrEqualTo($to) ? $from : $to->startOfMonth();
    }

    protected static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && FieldInput::isDate($value) ? CarbonImmutable::parse($value) : null;
    }
}

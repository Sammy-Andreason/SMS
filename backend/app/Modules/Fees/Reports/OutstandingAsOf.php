<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\ClassesOn;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Fees outstanding as of a day (plan G5, D52; the fees plan's C14 carry): by the class each student was in on that day
 * (ClassesOn), what they owed then, read from the ledger's party balances on Fees receivable as of the day
 * (PartyBalances); a row for balances of students in no class then; the total; the books' Fees receivable on the day,
 * the account's own balance read apart (AccountTotals); and the difference, which must be nothing. Param `day` (a real
 * day, else today). The month-end pack prints it as of the month's last day.
 */
final class OutstandingAsOf extends FeeReport
{
    public const string KEY = FeeReports::OUTSTANDING_AS_OF;

    public function period(array $params): string
    {
        return (string) __('fees.reports.as_of', ['day' => FeeReports::dayText(self::day($params))]);
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.class'),
            Column::make('outstanding', 'fees.reports.column.outstanding'),
        ];
    }

    public function rows(array $params): iterable
    {
        $day = self::day($params);
        $balances = app(PartyBalances::class)->balances(ChargeIssued::RECEIVABLE, PartyKind::Student, $day);
        $classes = ClassesOn::of(array_map(strval(...), array_keys($balances)), $day);

        /** @var array<string, array{name: string, position: int, outstanding: Money}> $byClass */
        $byClass = [];
        $noClass = Money::zero();
        foreach ($balances as $studentId => $owed) {
            $class = $classes[(string) $studentId] ?? null;
            if ($class === null) {
                $noClass = $noClass->plus($owed);

                continue;
            }
            $byClass[$class['class_id']] ??= ['name' => $class['name'], 'position' => $class['position'], 'outstanding' => Money::zero()];
            $byClass[$class['class_id']]['outstanding'] = $byClass[$class['class_id']]['outstanding']->plus($owed);
        }
        uasort($byClass, fn (array $a, array $b): int => [$a['position'], $a['name']] <=> [$b['position'], $b['name']]);

        foreach ($byClass as $class) {
            yield ['name' => $class['name'], 'outstanding' => $class['outstanding']];
        }
        if (! $noClass->isZero()) {
            yield ['name' => (string) __('fees.reports.outstanding_as_of.no_class'), 'outstanding' => $noClass];
        }
        $total = Money::sum($balances);
        yield ['name' => (string) __('fees.reports.total'), 'outstanding' => $total];

        $account = app(ChartAccounts::class)->idForMapping(ChargeIssued::RECEIVABLE) ?? throw new LogicException('The school has no Fees receivable account.');
        $books = app(AccountTotals::class)->balance($account, $day);
        yield ['name' => (string) __('fees.reports.books_receivable'), 'outstanding' => $books];
        yield ['name' => (string) __('fees.reports.difference'), 'outstanding' => $total->minusAllowingNegative($books)];
    }

    /** @param  array<string, mixed>  $params */
    private static function day(array $params): CarbonImmutable
    {
        return CarbonImmutable::parse(FeeReports::resolve(self::KEY, $params)['day']);
    }
}

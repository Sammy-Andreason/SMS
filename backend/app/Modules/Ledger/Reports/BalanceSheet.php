<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Calculation\AccumulatedSurplus;
use App\Modules\Ledger\Calculation\StatementRows;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Modules\Ledger\Queries\StatementReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * The balance sheet (design 8.1; plan G1, M14; D47) as of `as_of`: assets, liabilities and equity under their groups
 * (StatementRows), each account's balance on its normal side. No closing entries post (D47), so equity ends with two
 * lines worked out here (AccumulatedSurplus): "Accumulated surplus", 3100's posted balance (found by its system key;
 * not listed on its own) plus every earlier financial year's income less expenditure, and "Surplus for the year to
 * date", the year's own. The year is the last financial year to begin on or before `as_of`. It ends with "Assets less
 * liabilities and equity (must be nothing)", which reads nothing because every journal balances. Opening balance
 * equity (3900) shows whenever it is not nothing, as any account does. Every journal counts, whatever its kind.
 */
final class BalanceSheet extends LedgerReport
{
    public const string KEY = 'ledger.balance_sheet';

    private const array TYPES = [AccountType::Asset, AccountType::Liability, AccountType::Equity];

    public function period(array $params): string
    {
        return (string) __('ledger.statement.as_of', ['date' => LedgerText::day(self::asOf($params))]);
    }

    public function columns(): array
    {
        return [
            Column::make('code', 'ledger.books.code'),
            Column::make('name', 'ledger.books.account'),
            Column::make('amount', 'ledger.statement.amount'),
        ];
    }

    public function rows(array $params): iterable
    {
        $asOf = self::asOf($params);
        $balances = StatementReads::balances($asOf, self::TYPES);
        $accounts = StatementReads::accounts(self::TYPES);

        // 3100 is folded into the accumulated surplus rather than listed.
        $surplusAccount = StatementReads::systemAccount(JournalTriggers::ACCUMULATED_SURPLUS);
        $postedOn3100 = $balances[$surplusAccount ?? ''] ?? Money::zero();
        unset($balances[$surplusAccount ?? '']);
        $accounts = array_values(array_filter($accounts, fn (array $account): bool => $account['id'] !== $surplusAccount));

        // Before the year: everything up to the day before it begins (all of it to `as_of` before the first year).
        $yearStart = StatementReads::yearStart($asOf);
        $before = $yearStart?->subDay() ?? $asOf;
        $beforeYear = StatementReads::incomeAndExpense(null, $before);
        $accumulated = AccumulatedSurplus::asOf($postedOn3100, $beforeYear['income'], $beforeYear['expense']);
        $inYear = $yearStart === null ? null : StatementReads::incomeAndExpense($yearStart, $asOf);
        $forYear = $inYear === null ? Money::zero() : AccumulatedSurplus::forYear($inYear['income'], $inYear['expense']);

        $rows = array_map(
            fn (array $row): array => ['row_kind' => $row['row_kind'], 'code' => $row['code'], 'name' => $row['label'], 'amount' => $row['amounts'][0] ?? null],
            StatementRows::withLines($accounts, [AccountType::Equity->value => [
                ['label' => (string) __('ledger.statement.accumulated_surplus'), 'amounts' => [$accumulated]],
                ['label' => (string) __('ledger.statement.surplus_for_year'), 'amounts' => [$forYear]],
            ]], $balances),
        );

        // Assets less liabilities and equity: nothing whenever the books balance.
        $types = array_column($accounts, 'type', 'id');
        $equity = StatementRows::ofType($balances, $types, AccountType::Equity)->plus($accumulated)->plus($forYear);
        $rows[] = [
            'row_kind' => 'total',
            'code' => null,
            'name' => (string) __('ledger.statement.must_be_nothing'),
            'amount' => StatementRows::ofType($balances, $types, AccountType::Asset)->minusAllowingNegative(StatementRows::ofType($balances, $types, AccountType::Liability))->minusAllowingNegative($equity),
        ];

        return $rows;
    }
}

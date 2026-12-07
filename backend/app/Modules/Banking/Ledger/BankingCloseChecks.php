<?php

declare(strict_types=1);

namespace App\Modules\Banking\Ledger;

use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\LinesInBooks;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Platform\Reporting\ReportDates;
use App\Platform\Settings\SchoolModules;
use Carbon\CarbonImmutable;

/**
 * Banking's item of a month's close checklist (tagged `ledger.close_checks`; design 3.12; plan F4, D43), a warning,
 * not a block (G4 lets the accountant pass it with a reason):
 * - `banking.reconciled`: every live bank account has a completed reconciliation as of the month's last day
 *   (the one that stands, ReconciliationReads::standing()) that is not in doubt (MatchReads::inDoubt()).
 * A bank with nothing to reconcile up to the month's end (no entry in the books and no statement line since the
 * switch-over, set aside or not) passes, as a petty cash float never used does (Payables' check); so does every bank
 * of a school where Banking is off, which cannot reconcile at all.
 */
final readonly class BankingCloseChecks implements CloseChecks
{
    public const string NAME = 'banking.reconciled';

    public function __construct(
        private SchoolModules $modules,
        private MoneyAccounts $accounts,
        private AccountTotals $totals,
        private BooksSetup $books,
        private ReconciliationReads $reads,
        private MatchReads $matches,
        private LinesInBooks $inBooks,
    ) {}

    public function forMonth(CarbonImmutable $month): array
    {
        $lastDay = ReportDates::calendarDay($month->endOfMonth());
        $switchOver = $this->books->switchOverDate();
        if (! $this->modules->isOn('banking') || $switchOver === null) {
            return [new CloseCheckResult(self::NAME, true, false)];
        }
        $problems = [];
        foreach ($this->accounts->list(MoneyKind::Bank) as $account) {
            $bank = BankAccount::query()->where('ledger_account_id', $account->id)->first();
            $done = $bank === null ? null : $this->reads->standing($bank, $lastDay);
            $words = ['account' => $account->name, 'day' => ReportDates::dayText($lastDay)];
            if ($done === null) {
                if ($this->used($account->id, $bank, $switchOver, $lastDay)) {
                    $problems[] = __('banking.close.not_reconciled', $words);
                }
            } elseif ($this->matches->inDoubt($done)) {
                $problems[] = __('banking.close.in_doubt', $words);
            }
        }

        return [new CloseCheckResult(self::NAME, $problems === [], false, $problems === [] ? null : implode(' ', array_map(strval(...), $problems)))];
    }

    /** Whether the bank has an entry in the books, or a statement line dated from the switch-over (set aside or not), up to $lastDay. */
    private function used(string $accountId, ?BankAccount $bank, CarbonImmutable $switchOver, CarbonImmutable $lastDay): bool
    {
        $movements = $this->totals->dailyMovements($accountId, $switchOver, $lastDay);
        if ($movements->days !== [] || ! $movements->before->isZero()) {
            return true;
        }

        if ($bank === null) {
            return false;
        }
        $lines = BankStatementLine::query()->where('bank_account_id', $bank->id)->where('txn_date', '<=', $lastDay->toDateString());
        // A line set aside still counts: only a reconciliation shows it was rightly left out (re-review minor 6).
        $this->inBooks->sinceSwitchOver($lines);

        return $lines->exists();
    }
}

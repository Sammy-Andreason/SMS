<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Queries\PettyCashReads;
use Carbon\CarbonImmutable;

/**
 * Payables' items of a month's close checklist (tagged `ledger.close_checks`; design 3.12, 3.15; plans E2b, E4, M6),
 * each a warning, not a block:
 * - `payables.bills_waiting`: no bill dated in the month is still a draft or waiting for the principal. Such a bill
 *   posts when it is approved, on today's date if its month is closed by then (ruling 5), so the month's expenses may be
 *   short of its bills.
 * - `payables.petty_cash_counted`: each live petty cash float has a count dated the month's last day (the latest entered
 *   that day stands) whose amount equals the float's ledger balance as of that day, worked out when the check runs: the
 *   ledger figure on the count row is only what the screen showed when it was entered, and a voucher dated back since
 *   moves the balance. A float that never had an entry up to the month's end (the chart's petty cash account in a school
 *   that does not use petty cash) has nothing to count and passes (E4 fix M1).
 */
final readonly class PayablesCloseChecks implements CloseChecks
{
    public const string NAME = 'payables.bills_waiting';

    public const string PETTY_CASH_COUNTED = 'payables.petty_cash_counted';

    public function __construct(private MoneyAccounts $accounts, private AccountTotals $totals, private BooksSetup $books, private PettyCashReads $pettyCash) {}

    public function forMonth(CarbonImmutable $month): array
    {
        $waiting = Bill::query()
            ->whereIn('status', [BillStatus::Draft, BillStatus::Submitted])
            ->whereBetween('bill_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->count();

        return [
            new CloseCheckResult(self::NAME, $waiting === 0, false, $waiting === 0 ? null : trans_choice('payables.close.bills_waiting', $waiting, ['count' => $waiting])),
            $this->pettyCashCounted($month),
        ];
    }

    private function pettyCashCounted(CarbonImmutable $month): CloseCheckResult
    {
        $lastDay = $month->endOfMonth()->startOfDay();
        $switchOver = $this->books->switchOverDate();
        if ($switchOver === null) {
            // Books not set up yet: no float has an entry to count.
            return new CloseCheckResult(self::PETTY_CASH_COUNTED, true, false);
        }
        $problems = [];
        foreach ($this->accounts->list(MoneyKind::PettyCash) as $float) {
            $count = $this->pettyCash->countOn($float->id, $lastDay);
            $movements = $this->totals->dailyMovements($float->id, $switchOver, $lastDay);
            if ($count === null && $movements->days === [] && $movements->before->isZero()) {
                continue;
            }
            // The ledger balance at the month's end is the movements' closing (one read, E4 re-review N3).
            $balance = $movements->closing();
            if ($count === null) {
                $problems[] = __('payables.close.petty_cash_not_counted', ['account' => $float->name, 'day' => $lastDay->format('j M Y')]);
            } elseif (! $count->counted_amount->equals($balance)) {
                $problems[] = __('payables.close.petty_cash_differs', ['account' => $float->name, 'counted' => $count->counted_amount->format(), 'ledger' => $balance->format()]);
            }
        }

        return new CloseCheckResult(self::PETTY_CASH_COUNTED, $problems === [], false, $problems === [] ? null : implode(' ', array_map(strval(...), $problems)));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\PayablesLocks;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Records a count of the cash in a petty cash or cash on hand account at the end of a day (design 3.15; plan E4, M6):
 * what was counted, with the ledger's balance as of that day as it stands now (AccountTotals::balance(), what the count
 * screen showed), and a note. Needs payables.pettycash.spend (the accountant's). It posts nothing: a difference is the
 * accountant's to explain and correct by a journal; the month close warns until the latest count on the month's last
 * day agrees with the balance worked out when the check runs (Ledger\PayablesCloseChecks).
 *
 * Refused: an account that is no live money account (`money_account_id|payables.cash_count.account_invalid`) or one of
 * another kind than petty cash or cash on hand (`money_account_id|payables.cash_count.account_kind`); a day after
 * today (`counted_on|payables.cash_count.date_future`); a count below nothing
 * (`counted_amount|payables.cash_count.amount_negative`). A recount is a new row and the latest of the day stands. Rows
 * are told apart by their time to the second (the table's unique key), so a second count of the same account and day
 * within one second (a double click) is refused (`counted_amount|payables.cash_count.too_soon`), never a server error.
 * The balance is read under the account's petty cash lock (lock order step 5), so a voucher of the float saving at
 * the same moment is either wholly in the figure or wholly after it.
 */
final readonly class RecordCashCount
{
    /** The table's unique key: one count of an account and day per moment (to the second). */
    private const string ONCE_A_MOMENT = 'cash_counts_one_a_moment_unique';

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private MoneyAccounts $accounts, private AccountTotals $totals) {}

    public function handle(string $moneyAccountId, CarbonImmutable $countedOn, Money $counted, ?string $note): CashCount
    {
        $this->current->require();
        $userId = AccessContext::require(PayablesPermission::PETTY_CASH)->userId;
        $note = FieldInput::text($note, new FieldError('note', 'payables.cash_count.note_too_long'), FieldInput::MAX_LONG_TEXT);
        $this->accounts->assertTakes($moneyAccountId, null,
            new FieldError('money_account_id', 'payables.cash_count.account_invalid'), new FieldError('money_account_id', 'payables.cash_count.account_invalid'));
        if (! $this->accounts->isMoneyAccount($moneyAccountId, MoneyKind::PettyCash) && ! $this->accounts->isMoneyAccount($moneyAccountId, MoneyKind::Cash)) {
            throw new FieldError('money_account_id', 'payables.cash_count.account_kind');
        }
        $day = CarbonImmutable::parse($countedOn->toDateString(), 'UTC');
        if ($day->toDateString() > $this->clock->today()->toDateString()) {
            throw new FieldError('counted_on', 'payables.cash_count.date_future');
        }
        if ($counted->compare(Money::zero()) < 0) {
            throw new FieldError('counted_amount', 'payables.cash_count.amount_negative');
        }

        try {
            return Transactions::run(function () use ($moneyAccountId, $day, $counted, $note, $userId): CashCount {
                PayablesLocks::pettyCash($moneyAccountId);
                $ledger = $this->totals->balance($moneyAccountId, $day);

                return CashCount::query()->create([
                    'money_account_id' => $moneyAccountId,
                    'counted_on' => $day->toDateString(),
                    'counted_amount' => $counted,
                    'ledger_amount' => $ledger->abs(),
                    'ledger_below_nothing' => $ledger->compare(Money::zero()) < 0,
                    'note' => $note,
                    'counted_by_user_id' => $userId,
                ]);
            });
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), self::ONCE_A_MOMENT)) {
                throw new FieldError('counted_amount', 'payables.cash_count.too_soon');
            }

            throw $e;
        }
    }
}

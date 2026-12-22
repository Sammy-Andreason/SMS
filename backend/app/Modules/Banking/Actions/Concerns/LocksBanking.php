<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions\Concerns;

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * The lock order Banking's Actions take, and its step 5 for the petty cash floats a transfer moves.
 *
 * The banking lock order (the plan's Global Constraints, steps 4 to 8; Payables' Actions\Concerns\LocksBills writes the
 * whole order down); an Action takes only the steps it needs, always in this order:
 * 4. the document's own row FOR UPDATE (a transfer or an adjustment being voided; a match being confirmed or voided,
 *    lockMatch(): a row lock that changes nothing yet, so an insert of the matcher waiting on no row lock never waits
 *    for it; a line set aside being voided, lockSetAside());
 * 5. the bank's details row FOR UPDATE, made when missing (EnsureBankAccounts::lockOne(): an adjustment, a statement
 *    import, every matching Action: RunMatcher, MatchByHand, ConfirmMatch, VoidMatch; from F4 a reconciliation; a line set
 *    aside, SetLineAside, and its void). An
 *    import and a matcher run take this one lock and no other row lock, and a match row is changed only after it, so
 *    no two of these Actions deadlock; the database's own match triggers take the same row again (MatchTriggers)
 *    before the Ledger's per journal line lock (MoneyLineGuard). A raw insert past the Actions takes the row's KEY
 *    SHARE for its foreign key first and the trigger then raises it to FOR UPDATE, so two such writers (or one and an
 *    Action, through the unique index) can deadlock: PostgreSQL aborts one, and the totals still hold; and the balance lock of each petty cash float and cash on hand account the document moves (MoneyAccounts::lockCash(), in id order;
 *    lockCash()): a transfer out of one, and the void of a transfer into one, is checked against its
 *    balance under it, so it never races a voucher, a cash count, a cash payment or another transfer of that account
 *    (ruling over plan note M7, widened to cash on hand by the owner after full test walk 2, Major 1). The bank is not
 *    guarded and takes no lock;
 * 5a. an account the user chose, FOR SHARE (ChartAccounts::lockPostable(): an adjustment's counter account);
 * 6. the entry month (Periods::lockOpenOrToday(), or Periods::lockReversalDay() for a void);
 * 8. Poster::post or reverse (the journal counter, then each line's account FOR SHARE).
 * There is no step 7: transfers and adjustments have no number of their own.
 */
trait LocksBanking
{
    /**
     * Steps 4 and 5 for a match: its row FOR UPDATE, then its bank's details row (EnsureBankAccounts::lockOne()).
     * The match, as locked.
     */
    private static function lockMatch(EnsureBankAccounts $details, BankMatch $match): BankMatch
    {
        $locked = BankMatch::query()->whereKey($match->id)->lockForUpdate()->firstOrFail();
        $details->lockOne($locked->ledger_account_id);

        return $locked;
    }

    /**
     * Steps 4 and 5 for a line set aside: its row FOR UPDATE, then its bank's details row (EnsureBankAccounts::lockOne()).
     * The set-aside row, as locked.
     */
    private static function lockSetAside(EnsureBankAccounts $details, BankLineSetAside $aside): BankLineSetAside
    {
        $locked = BankLineSetAside::query()->whereKey($aside->id)->lockForUpdate()->firstOrFail();
        $details->lockOne(BankAccount::query()->findOrFail($locked->bank_account_id)->ledger_account_id);

        return $locked;
    }

    /**
     * Step 5: the balance lock of each of $accountIds that is a live petty cash float or cash on hand account
     * (MoneyAccounts::lockCash()), in id order, held until the transaction ends; those accounts by id, true for a float
     * and false for cash on hand.
     *
     * @param  list<string>  $accountIds
     * @return array<string, bool>
     */
    private static function lockCash(MoneyAccounts $accounts, array $accountIds): array
    {
        $ids = array_values(array_unique($accountIds));
        sort($ids);
        $guarded = [];
        foreach ($ids as $id) {
            if ($accounts->lockCash($id)) {
                $guarded[$id] = $accounts->isMoneyAccount($id, MoneyKind::PettyCash);
            }
        }

        return $guarded;
    }
}

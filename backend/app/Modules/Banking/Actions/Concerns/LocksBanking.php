<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions\Concerns;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * What the transfer and adjustment Actions share: the lock order they take, and the day an entry may be made on.
 *
 * The banking lock order (the plan's Global Constraints, steps 4 to 8; Payables' Actions\Concerns\LocksBills writes the
 * whole order down); an Action takes only the steps it needs, always in this order:
 * 4. the document's own row FOR UPDATE (a transfer or an adjustment being voided);
 * 5. the balance lock of each petty cash float the document moves (MoneyAccounts::lockBalance(), in id order;
 *    lockFloats()): a transfer out of a float, and the void of a transfer into one, is checked against the float's
 *    balance under it, so it never races a voucher, a cash count or another transfer of that float (ruling over plan
 *    note M7). Cash on hand and the bank are not guarded and take no lock;
 * 5a. an account the user chose, FOR SHARE (ChartAccounts::lockPostable(): an adjustment's counter account);
 * 6. the entry month (Periods::lockOpenOrToday(), or Periods::lockReversalDay() for a void);
 * 8. Poster::post or reverse (the journal counter, then each line's account FOR SHARE).
 * There is no step 7: transfers and adjustments have no number of their own.
 */
trait LocksBanking
{
    /**
     * Step 5: the balance lock of each of $accountIds that is a live petty cash float, in id order, held until the
     * transaction ends; the floats, by id.
     *
     * @param  list<string>  $accountIds
     * @return array<string, true>
     */
    private static function lockFloats(MoneyAccounts $accounts, array $accountIds): array
    {
        $floats = array_values(array_unique(array_filter($accountIds, fn (string $id): bool => $accounts->isMoneyAccount($id, MoneyKind::PettyCash))));
        sort($floats);
        foreach ($floats as $id) {
            $accounts->lockBalance($id);
        }

        return array_fill_keys($floats, true);
    }

    /**
     * Refuses $day after the school's today ($future) or before the switch-over date ($beforeSwitchOver); books not set
     * up is the ledger's own refusal.
     */
    private static function assertDay(SchoolClock $clock, BooksSetup $books, CarbonImmutable $day, FieldError $future, FieldError $beforeSwitchOver): void
    {
        if ($day->toDateString() > $clock->today()->toDateString()) {
            throw $future;
        }
        $switchOver = $books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day->toDateString() < $switchOver->toDateString()) {
            throw $beforeSwitchOver;
        }
    }
}

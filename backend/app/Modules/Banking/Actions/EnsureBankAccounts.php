<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A details row for every live bank of the school's chart that has none (plan M12): named after the ledger account,
 * with no number and the generic statement reader (`mapped`, D44). Run when Banking is switched on (SwitchBankingOn) and
 * whenever the bank accounts screen opens, so a bank added to the chart since (Ledger's AddBankAccount) is listed.
 * Needs banking.account.manage. Each row is saved in a savepoint of its own (DB::transaction, never flattened): a
 * second run at the same moment meets the `(school_id, ledger_account_id)` unique and leaves the first's row, so a bank
 * gets one row however often it runs. Audited by Auditable.
 */
final readonly class EnsureBankAccounts
{
    public function __construct(private CurrentSchool $current, private MoneyAccounts $accounts) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(BankingPermission::ACCOUNT);

        $held = [];
        foreach (BankAccount::query()->get(['ledger_account_id']) as $row) {
            $held[$row->ledger_account_id] = true;
        }
        foreach ($this->accounts->list(MoneyKind::Bank) as $bank) {
            if (isset($held[$bank->id])) {
                continue;
            }
            try {
                DB::transaction(fn () => (new BankAccount(['ledger_account_id' => $bank->id, 'bank_name' => $bank->name]))->save());
            } catch (UniqueConstraintViolationException) {
                // Made meanwhile by another run: one row stands.
            }
        }
    }
}

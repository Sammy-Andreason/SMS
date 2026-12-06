<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The details rows of the school's banks (plan M12): one per live bank of the chart, named after the ledger account,
 * with no number and the generic statement reader (`mapped`, D44).
 *
 * handle() makes every missing row: run when Banking is switched on (SwitchBankingOn) and when the Bank accounts screen
 * opens. It needs banking.account.manage.
 *
 * lockOne() is the one way a Banking Action reaches one bank's row (an adjustment now; from F2 a statement import, a
 * match, a reconciliation): the row FOR UPDATE (lock order step 5, Concerns\LocksBanking), made first when the bank was
 * added to the chart after Banking was switched on and nobody has opened the Bank accounts screen since. So no Action
 * assumes the row exists. It checks no permission (its caller checks its own) and needs the caller's transaction.
 * Refused (`bank_account|banking.account.not_a_bank`) for an account that is not a live bank of the school.
 *
 * Each row is made in a savepoint of its own (DB::transaction, never flattened): one made at the same moment by
 * another run meets the `(school_id, ledger_account_id)` unique and leaves the first's row. Audited by Auditable.
 */
final readonly class EnsureBankAccounts
{
    public function __construct(private CurrentSchool $current, private MoneyAccounts $accounts) {}

    public function handle(): void
    {
        $this->current->require();
        AccessContext::require(BankingPermission::ACCOUNT);

        $held = BankAccount::query()->pluck('ledger_account_id')->flip();
        foreach ($this->accounts->list(MoneyKind::Bank) as $bank) {
            if (! $held->has($bank->id)) {
                self::make($bank);
            }
        }
    }

    /** $ledgerAccountId's details row, FOR UPDATE until the caller's transaction ends; made when missing. */
    public function lockOne(string $ledgerAccountId): BankAccount
    {
        Transactions::requireTransaction('EnsureBankAccounts::lockOne');
        $bank = array_values(array_filter($this->accounts->list(MoneyKind::Bank), fn (MoneyAccountOption $option): bool => $option->id === $ledgerAccountId))[0]
            ?? throw new FieldError('bank_account', 'banking.account.not_a_bank');

        $row = BankAccount::query()->where('ledger_account_id', $bank->id)->lockForUpdate()->first();
        if ($row === null) {
            self::make($bank);
            $row = BankAccount::query()->where('ledger_account_id', $bank->id)->lockForUpdate()->firstOrFail();
        }

        return $row;
    }

    private static function make(MoneyAccountOption $bank): void
    {
        try {
            DB::transaction(fn () => (new BankAccount(['ledger_account_id' => $bank->id, 'bank_name' => $bank->name]))->save());
        } catch (UniqueConstraintViolationException) {
            // Made meanwhile by another run: one row stands.
        }
    }
}

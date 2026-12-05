<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\AccountInUse;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;

/**
 * Archives an account of the current school (never deletes it); Auditable writes `ledger.account.archived`.
 * Refused (`account`, `ledger.account.in_use`) while a mapping points at it, or any module's AccountUsage (tagged
 * `ledger.account_usage`) reports it used, as a fee head does its income account: so a system-key account is
 * archived only once nothing that recognises it uses it. A group is refused (`ledger.account.has_children`) while a
 * live account is under it. An account already archived is left as it is.
 *
 * The checks run on the account's row re-read and locked (FOR UPDATE) in the archive's own transaction, never on
 * the caller's copy, so a module that takes a share lock on the account before pointing at it (C1's fee-head save,
 * through ChartAccounts) cannot slip in between the checks and the archive.
 * ledger.setup.manage (SaveAccount::PERMISSION), asked here as well as by the screens (phase L review I7).
 */
final readonly class ArchiveAccount
{
    public function __construct(private AccountInUse $inUse) {}

    public function handle(LedgerAccount $account): void
    {
        AccessContext::require(SaveAccount::PERMISSION);

        Transactions::run(function () use ($account): void {
            $locked = LedgerAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->archived_at !== null) {
                return;
            }

            if ($this->inUse->check($locked->id)) {
                throw new FieldError('account', 'ledger.account.in_use');
            }

            if (LedgerAccount::query()->live()->where('parent_id', $locked->id)->exists()) {
                throw new FieldError('account', 'ledger.account.has_children');
            }

            $locked->archived_at = now();
            $locked->save();
            $account->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}

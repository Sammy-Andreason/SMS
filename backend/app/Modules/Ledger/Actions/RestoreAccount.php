<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;

/**
 * Brings an archived account back (O17); Auditable writes `ledger.account.restored`. Never under an archived group
 * (`account`, `ledger.account.parent_archived`): the group is restored first. A live account is left as it is. As
 * ArchiveAccount, it works on the account's row re-read and locked in its own transaction.
 */
final readonly class RestoreAccount
{
    public function handle(LedgerAccount $account): void
    {
        Transactions::run(function () use ($account): void {
            $locked = LedgerAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->archived_at === null) {
                return;
            }

            if ($locked->parent_id !== null && LedgerAccount::query()->whereKey($locked->parent_id)->whereNotNull('archived_at')->exists()) {
                throw new FieldError('account', 'ledger.account.parent_archived');
            }

            $locked->archived_at = null;
            $locked->save();
            $account->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}

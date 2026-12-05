<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;

/**
 * Brings an archived account back (O17); Auditable writes `ledger.account.restored`. Never under an archived group
 * (`account`, `ledger.account.parent_archived`): the group is restored first. A live account is left as it is. As
 * ArchiveAccount, it works on the account's row re-read and locked in its own transaction, and holds its group's row
 * FOR SHARE while it checks it, so the group's archive cannot cross it.
 * ledger.setup.manage (SaveAccount::PERMISSION), asked here as well as by the screens (phase L review I7).
 */
final readonly class RestoreAccount
{
    public function handle(LedgerAccount $account): void
    {
        AccessContext::require(SaveAccount::PERMISSION);

        Transactions::run(function () use ($account): void {
            $locked = LedgerAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($locked->archived_at === null) {
                return;
            }

            // The group held FOR SHARE: an ArchiveAccount of it (FOR UPDATE, then a look for live accounts) waits for
            // this restore and then sees the account live, or this waits for it and sees the group archived.
            $group = $locked->parent_id === null ? null : LedgerAccount::query()->sharedLock()->find($locked->parent_id);
            if ($group?->archived_at !== null) {
                throw new FieldError('account', 'ledger.account.parent_archived');
            }

            $locked->archived_at = null;
            $locked->save();
            $account->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}

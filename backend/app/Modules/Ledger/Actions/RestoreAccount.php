<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Http\FieldError;

/**
 * Brings an archived account back (O17); Auditable writes `ledger.account.restored`. Never under an archived group
 * (`account`, `ledger.account.parent_archived`): the group is restored first. A live account is left as it is.
 */
final readonly class RestoreAccount
{
    public function handle(LedgerAccount $account): void
    {
        if ($account->archived_at === null) {
            return;
        }

        if ($account->parent_id !== null && LedgerAccount::query()->whereKey($account->parent_id)->whereNotNull('archived_at')->exists()) {
            throw new FieldError('account', 'ledger.account.parent_archived');
        }

        $account->archived_at = null;
        $account->save();
    }
}

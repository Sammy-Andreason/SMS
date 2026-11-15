<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\AccountName;
use App\Platform\Http\FieldError;

/**
 * Renames a money account (Books setup names the template's "Bank account 1" after the school's bank). Any other
 * account is refused (`account`, `ledger.account.not_money`), and so is an archived one (`ledger.account.archived`);
 * a blank name too (`name`, `ledger.account.name_required`).
 */
final readonly class NameMoneyAccount
{
    public function handle(LedgerAccount $account, string $name): LedgerAccount
    {
        if ($account->money_kind === null) {
            throw new FieldError('account', 'ledger.account.not_money');
        }

        if ($account->archived_at !== null) {
            throw new FieldError('account', 'ledger.account.archived');
        }

        $account->name = AccountName::parse($name);
        $account->save();

        return $account;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use Illuminate\Contracts\Container\Container;

/**
 * Archives an account of the current school (never deletes it); Auditable writes `ledger.account.archived`.
 * Refused (`account`, `ledger.account.in_use`) while a mapping points at it, or any module's AccountUsage (tagged
 * `ledger.account_usage`) reports it used, as a fee head does its income account: so a system-key account is
 * archived only once nothing that recognises it uses it. A group is refused (`ledger.account.has_children`) while a
 * live account is under it. An account already archived is left as it is.
 */
final readonly class ArchiveAccount
{
    public function __construct(private Container $container) {}

    public function handle(LedgerAccount $account): void
    {
        if ($account->archived_at !== null) {
            return;
        }

        if (AccountMapping::query()->where('account_id', $account->id)->exists() || $this->usedByAModule($account->id)) {
            throw new FieldError('account', 'ledger.account.in_use');
        }

        if (LedgerAccount::query()->live()->where('parent_id', $account->id)->exists()) {
            throw new FieldError('account', 'ledger.account.has_children');
        }

        Transactions::run(function () use ($account): void {
            $account->archived_at = now();
            $account->save();
        });
    }

    private function usedByAModule(string $accountId): bool
    {
        foreach ($this->container->tagged(ChartAccounts::USAGE_TAG) as $usage) {
            if ($usage instanceof AccountUsage && $usage->usesAccount($accountId)) {
                return true;
            }
        }

        return false;
    }
}

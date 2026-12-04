<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Contracts\Container\Container;

/**
 * Whether an account is in use: a mapping points at it, or a module's AccountUsage (tagged `ledger.account_usage`)
 * reports it used, the ledger's own JournalAccountUsage (posted lines) among them. Such an account is not archived
 * (ArchiveAccount) and keeps its type and postability (SaveAccount). Ask it with the account's row locked FOR UPDATE.
 *
 * Also the one rule of what a change to an account may touch, for SaveAccount (which refuses by it) and the account
 * form (which disables the fields by it): hasLines() and kindFixed().
 */
final readonly class AccountInUse
{
    public function __construct(private Container $container, private JournalAccountUsage $lines) {}

    /** An account with journal lines changes only its name and cash flow activity (`ledger.account.kind_fixed`). */
    public function hasLines(string $accountId): bool
    {
        return $this->lines->usesAccount($accountId);
    }

    /**
     * Whether $account keeps its type and postability (`ledger.account.kind_fixed`): a money, control or system-key
     * account, or one in use (check(), which counts its lines too).
     */
    public function kindFixed(LedgerAccount $account): bool
    {
        return $account->money_kind !== null || $account->is_control || $account->system_key !== null || $this->check($account->id);
    }

    public function check(string $accountId): bool
    {
        if (AccountMapping::query()->where('account_id', $accountId)->exists()) {
            return true;
        }

        foreach ($this->container->tagged(ChartAccounts::USAGE_TAG) as $usage) {
            if ($usage instanceof AccountUsage && $usage->usesAccount($accountId)) {
                return true;
            }
        }

        return false;
    }
}

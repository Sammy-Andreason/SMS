<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use Illuminate\Contracts\Container\Container;

/**
 * Whether an account is in use: a mapping points at it, or a module's AccountUsage (tagged `ledger.account_usage`)
 * reports it used, the ledger's own JournalAccountUsage (posted lines) among them. Such an account is not archived
 * (ArchiveAccount) and keeps its type and postability (SaveAccount). Ask it with the account's row locked FOR UPDATE.
 */
final readonly class AccountInUse
{
    public function __construct(private Container $container) {}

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

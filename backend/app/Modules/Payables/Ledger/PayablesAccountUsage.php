<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Payables\Models\Supplier;

/**
 * Payables' use of the ledger's accounts (tagged `ledger.account_usage`): an account is used while any supplier,
 * archived or not, names it as its default expense account, so ArchiveAccount refuses it (and ResetBooksSetup refuses
 * the reset). An archived supplier counts, so RestoreSupplier finds its default as it was. Later tasks add a bill
 * line, a payment and a voucher.
 *
 * A plain read with no lock (design 5.5 rule 1): ArchiveAccount asks it while it holds the account FOR UPDATE, and
 * SaveSupplier holds the account FOR SHARE until its supplier commits, so the two never cross.
 */
final readonly class PayablesAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return Supplier::query()->where('default_expense_account_id', $accountId)->exists();
    }
}

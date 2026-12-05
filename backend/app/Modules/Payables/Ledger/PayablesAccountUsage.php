<?php

declare(strict_types=1);

namespace App\Modules\Payables\Ledger;

use App\Modules\Ledger\Contracts\AccountUsage;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\Supplier;

/**
 * Payables' use of the ledger's accounts (tagged `ledger.account_usage`): an account is used while any supplier,
 * archived or not, names it as its default expense account, and while a line of a bill waiting for the principal or
 * approved is charged to it (E2a: an approved bill's journal holds it too; a waiting one would otherwise lose the
 * account it is to post to). So ArchiveAccount refuses it (and ResetBooksSetup refuses the reset). An archived
 * supplier counts, so RestoreSupplier finds its default as it was. A money account a payment left (E3), voided or not,
 * is in use too: its journal and its reversal name it. Later tasks add a petty cash voucher.
 *
 * A plain read with no lock (design 5.5 rule 1): ArchiveAccount asks it while it holds the account FOR UPDATE, and
 * SaveSupplier, SubmitBill, the bill approvals and PayBills hold the account FOR SHARE until they commit, so the two never
 * cross.
 */
final readonly class PayablesAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return Supplier::query()->where('default_expense_account_id', $accountId)->exists()
            || BillLine::query()->where('expense_account_id', $accountId)
                ->whereHas('bill', fn ($bill) => $bill->whereIn('status', [BillStatus::Submitted, BillStatus::Approved]))->exists()
            || BillPayment::query()->where('paid_from_account_id', $accountId)->exists();
    }
}

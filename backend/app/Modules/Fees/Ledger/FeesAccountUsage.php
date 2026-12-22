<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Ledger\Contracts\AccountUsage;

/**
 * Fees' use of the ledger's accounts (tagged `ledger.account_usage`): an account is used while any fee head, archived
 * or not, names it as its income or concession account, or any payment, voided or not, was paid into it (its
 * deposit account, C7a), or any security deposit, voided or not, was paid into it (pilot plan B2.2a), or any
 * refund, voided or not, was paid from it (C10b), or any deposit release's refund, voided or not (pilot plan B2.5), so ArchiveAccount refuses it (and ResetBooksSetup refuses the reset). An archived head
 * counts, so RestoreFeeHead finds its accounts as they were; a voided payment counts, as its receipt still names it.
 *
 * A plain read with no lock (design 5.5 rule 1): ArchiveAccount asks it while it holds the account FOR UPDATE, and
 * SaveFeeHead holds the account FOR SHARE until its head commits, so the two never cross.
 */
final readonly class FeesAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return FeeHead::query()
            ->where(fn ($query) => $query->where('income_account_id', $accountId)->orWhere('concession_account_id', $accountId))
            ->exists()
            || FeePayment::query()->where('deposit_account_id', $accountId)->exists()
            || FeeDeposit::query()->where('deposit_account_id', $accountId)->exists()
            || FeeRefund::query()->where('paid_from_account_id', $accountId)->exists()
            || FeeDepositRelease::query()->where('paid_from_account_id', $accountId)->exists();
    }
}

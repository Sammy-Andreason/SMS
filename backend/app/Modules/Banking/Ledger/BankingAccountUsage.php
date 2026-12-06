<?php

declare(strict_types=1);

namespace App\Modules\Banking\Ledger;

use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\AccountUsage;

/**
 * Banking's use of the ledger's accounts (tagged `ledger.account_usage`, as Payables' PayablesAccountUsage): an account
 * a transfer left or reached, or an adjustment's bank or counter account, voided or not (its journal and its reversal
 * name it), or a bank with an imported statement (F2: its lines wait to be matched and reconciled), is in use, so
 * ArchiveAccount refuses it (and ResetBooksSetup refuses the reset). A bank's details row alone is not a use: every
 * bank has one once Banking is on (EnsureBankAccounts), and a closed bank account with no entries may still be
 * archived.
 *
 * A plain read with no lock (design 5.5 rule 1): ArchiveAccount asks it while it holds the account FOR UPDATE, and the
 * Poster holds each line's account FOR SHARE until the document commits, so the two never cross.
 */
final readonly class BankingAccountUsage implements AccountUsage
{
    public function usesAccount(string $accountId): bool
    {
        return MoneyTransfer::query()->where(fn ($query) => $query->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId))->exists()
            || BankAdjustment::query()->where(fn ($query) => $query->where('bank_ledger_account_id', $accountId)->orWhere('counter_account_id', $accountId))->exists()
            || BankStatement::query()->whereHas('bankAccount', fn ($query) => $query->where('ledger_account_id', $accountId))->exists();
    }
}

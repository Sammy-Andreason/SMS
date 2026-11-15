<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * What kind of money a money account holds (amendment A1): a payment points at a ledger account with a money kind.
 * Allowed only on a postable asset account (CHECK ledger_accounts_money_kind_on_postable_asset).
 */
enum MoneyKind: string
{
    case Bank = 'bank';
    case Cash = 'cash';
    case PettyCash = 'petty_cash';
}

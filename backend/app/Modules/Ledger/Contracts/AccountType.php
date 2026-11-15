<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The type of a ledger account (ARCHITECTURE 4.1). In Contracts, not at the module root, because the modules that
 * post (Fees) ask ChartAccounts for accounts of a type, and a feature module is reached only through its Contracts.
 */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case Expense = 'expense';
}

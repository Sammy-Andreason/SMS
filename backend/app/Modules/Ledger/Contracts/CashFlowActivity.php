<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * Where an account's cash movements fall in the direct-method cash flow statement (amendment A1, design 8.3).
 * Money accounts and accounts no cash moves against have none.
 */
enum CashFlowActivity: string
{
    case Operating = 'operating';
    case Investing = 'investing';
    case Financing = 'financing';
}

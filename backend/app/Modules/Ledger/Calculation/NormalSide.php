<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Money\Money;

/**
 * An account's movement signed by its normal side (ARCHITECTURE 4.1; C14, review M1): debits less credits for an asset
 * or an expense, credits less debits for a liability, equity or income. Pure.
 */
final class NormalSide
{
    public static function net(AccountType $type, Money $debit, Money $credit): Money
    {
        return self::isDebit($type) ? $debit->minusAllowingNegative($credit) : $credit->minusAllowingNegative($debit);
    }

    /** Whether the account's balance grows with debits: an asset or an expense. */
    public static function isDebit(AccountType $type): bool
    {
        return $type === AccountType::Asset || $type === AccountType::Expense;
    }
}

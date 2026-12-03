<?php

declare(strict_types=1);

namespace App\Modules\Fees;

use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * How a refund is paid (design 3.6, D25): by bank transfer, by cheque, or in cash, each from a money account of its
 * kind (the C7a ruling for payments, mirrored for refunds: a transfer or a cheque from a bank account, cash from
 * cash on hand, never petty cash). A transfer's journal number or a cheque's number is its reference; cash has none.
 */
enum RefundMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case Cash = 'cash';

    /** The kind of money account a refund by this method is paid from. */
    public function accountKind(): MoneyKind
    {
        return $this === self::Cash ? MoneyKind::Cash : MoneyKind::Bank;
    }

    /** Whether a refund by this method carries its reference (a transfer's journal number, a cheque's number). */
    public function needsReference(): bool
    {
        return $this !== self::Cash;
    }
}

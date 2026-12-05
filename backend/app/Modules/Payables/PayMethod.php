<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * How a supplier is paid (design 3.9; plan E3): a bank transfer or a cheque, from a bank account, with its transfer
 * (bank journal) or cheque number; or cash, from cash on hand, with none. Never from petty cash: that float is spent by
 * petty cash vouchers (E4).
 */
enum PayMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case Cash = 'cash';

    /** The kind of money account a payment by this method leaves: its one P13 credit line, the line a statement matches. */
    public function accountKind(): MoneyKind
    {
        return $this === self::Cash ? MoneyKind::Cash : MoneyKind::Bank;
    }

    /** Whether a payment by this method carries its transfer or cheque number (the `reference_by_method` CHECK). */
    public function needsReference(): bool
    {
        return $this !== self::Cash;
    }

    /**
     * The methods as the pay screen offers them, labelled.
     *
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $method) {
            $options[$method->value] = (string) __('payables.payment.method.'.$method->value);
        }

        return $options;
    }
}

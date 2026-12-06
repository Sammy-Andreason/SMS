<?php

declare(strict_types=1);

namespace App\Modules\Banking;

/** Which way a bank adjustment moved the bank's money (design 3.10, 4.4 P16 and P17): a charge out, or interest in. */
enum AdjustmentDirection: string
{
    /** The bank took money (a charge, P16): debit the counter account, credit the bank. */
    case MoneyOut = 'money_out';

    /** The bank paid money in (interest, P17): debit the bank, credit the counter account. */
    case MoneyIn = 'money_in';

    /** The mapping key of the counter account used when none is chosen. */
    public function defaultMapping(): string
    {
        return match ($this) {
            self::MoneyOut => 'banking.charges',
            self::MoneyIn => 'banking.interest',
        };
    }

    /** The translation key of its name on a screen. */
    public function labelKey(): string
    {
        return match ($this) {
            self::MoneyOut => 'banking.adjustment.direction.money_out',
            self::MoneyIn => 'banking.adjustment.direction.money_in',
        };
    }
}

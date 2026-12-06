<?php

declare(strict_types=1);

namespace App\Modules\Banking;

use App\Platform\Money\Money;

/**
 * Which way a bank balance stands (design 3.10; plan notes): money columns never go negative, so a statement's balance
 * is stored as an amount and this sign beside it. In credit the bank holds the school's money; overdrawn the school
 * owes the bank, read as a negative balance.
 */
enum BalanceSign: string
{
    case Credit = 'credit';

    case Overdrawn = 'overdrawn';

    /** $amount (its size) as a signed balance: below zero when overdrawn. */
    public function signed(Money $amount): Money
    {
        return $this === self::Overdrawn ? Money::zero()->minusAllowingNegative($amount->abs()) : $amount->abs();
    }

    /** The sign of a signed balance: overdrawn below zero, in credit at zero or above. */
    public static function of(Money $signed): self
    {
        return $signed->chhetrum < 0 ? self::Overdrawn : self::Credit;
    }

    /** $amount with this sign, as screens show a balance: "Nu. 500.00, overdrawn". */
    public function shown(Money $amount): string
    {
        return (string) __('banking.balance.shown', ['amount' => $amount->abs()->format(), 'sign' => __($this->labelKey())]);
    }

    /** The translation key of its name on a screen. */
    public function labelKey(): string
    {
        return match ($this) {
            self::Credit => 'banking.balance.credit',
            self::Overdrawn => 'banking.balance.overdrawn',
        };
    }
}

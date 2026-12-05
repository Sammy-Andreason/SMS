<?php

declare(strict_types=1);

namespace App\Modules\Payables\Calculation;

use App\Platform\Money\Money;

/**
 * What is still owed on an approved bill (design 3.9): its total less what payments that stand have put on it. Never
 * below nothing: a payment never takes a bill beyond what it owes (E3, Review Focus 1), so an allocation above the
 * total is a broken book, and Money refuses to go negative.
 */
final class BillOwed
{
    public static function of(Money $total, Money $allocated): Money
    {
        return $total->minus($allocated);
    }
}

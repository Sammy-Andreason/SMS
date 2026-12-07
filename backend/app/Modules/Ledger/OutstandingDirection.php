<?php

declare(strict_types=1);

namespace App\Modules\Ledger;

use App\Modules\Ledger\Contracts\Side;

/**
 * Which way an item outstanding at switch-over moves the bank when it presents (Phase F review I-3): a cheque written
 * and not yet presented takes money out, a deposit not yet credited brings money in.
 */
enum OutstandingDirection: string
{
    case In = 'in';

    case Out = 'out';

    /** Its side on the bank: in is a debit, out a credit. */
    public function side(): Side
    {
        return $this === self::In ? Side::Debit : Side::Credit;
    }

    /** The translation key of its name on a screen. */
    public function labelKey(): string
    {
        return match ($this) {
            self::In => 'ledger.outstanding.direction.in',
            self::Out => 'ledger.outstanding.direction.out',
        };
    }
}

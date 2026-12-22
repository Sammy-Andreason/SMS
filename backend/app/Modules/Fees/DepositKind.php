<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * What a security deposit is (pilot plan B2.2a): money received from the family (`received`, RecordDeposit, P24), or
 * a deposit already held on the switch-over day, brought from the old books (`opening`, P25, a later task).
 */
enum DepositKind: string
{
    case Received = 'received';
    case Opening = 'opening';
}

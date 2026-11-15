<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * A module's tie-outs of its subledgers to their control accounts (plan N9: the Ledger cannot import Fees, so Fees
 * gives its checks through this contract). Implementations are tagged `ledger.subledger_checks` (TAG) in their
 * module's provider; ledger:verify runs every check of every tagged implementation.
 */
interface SubledgerChecks
{
    public const string TAG = 'ledger.subledger_checks';

    /** @return list<SubledgerCheck> */
    public function checks(): array;
}
